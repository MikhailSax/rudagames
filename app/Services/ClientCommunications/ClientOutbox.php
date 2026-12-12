<?php

namespace App\Services\ClientCommunications;

use App\Models\ClientMessage;
use App\Models\Participant;
use App\Services\ParticipantAuth\Provider;
use App\Services\RegistrationNotifications\Messenger;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class ClientOutbox
{
    public function __construct(private Messenger $messenger) {}

    public function problem(Participant $participant, string $kind): ?string
    {
        $gameNotice = in_array($kind, [ClientMessage::GAME_NOTICE, ClientMessage::SUBSCRIBER_GAME_NOTICE], true);
        if ($participant->chat_revoked_at !== null
            || ($participant->notification_status === Participant::REVOKED && $participant->last_inbound_at === null && $participant->chat_allowed_at === null)) {
            return 'Разрешение на сообщения отозвано';
        }
        if ($participant->messenger_id === null
            || ($participant->notification_status !== Participant::ENABLED && $participant->last_inbound_at === null && $participant->chat_allowed_at === null)) {
            return 'Клиент ещё не подключил диалог в мессенджере';
        }
        if (($kind === 'campaign' || $gameNotice) && ! $participant->hasAvailableMessengerChat()) {
            return 'Клиент ещё не подключил диалог в мессенджере';
        }
        if (($gameNotice || in_array($kind, ['after_game', 'feedback', 'welcome'], true)) && $participant->notification_status !== Participant::ENABLED) {
            return 'Клиент не включил уведомления об играх';
        }
        if (in_array($kind, ['campaign', ClientMessage::SUBSCRIBER_GAME_NOTICE], true) && $participant->marketing_consent_at === null) {
            return 'Клиент не подписан на рассылку';
        }
        if ($kind === 'welcome' && ! $participant->hasAvailableMessengerChat()) {
            return 'Клиент ещё не подключил диалог в мессенджере';
        }
        if ($kind === 'after_game' && ! config('games.delivery_enabled')) {
            return 'Отправка уведомлений об играх выключена';
        }
        if (! $this->messenger->configured($participant->provider)) {
            return 'Канал отправки не настроен';
        }

        return null;
    }

    public function run(AfterGameMessages $afterGame): void
    {
        $gameMessagesEnabled = config('games.delivery_enabled');
        if ($gameMessagesEnabled) {
            $afterGame->queueDue();
        }

        $welcome = ClientMessage::query()->where('kind', 'welcome');
        (clone $welcome)->whereIn('status', ['blocked', 'pending'])->where('occurred_at', '<=', now('UTC')->subDay())
            ->update(['status' => 'skipped', 'last_error' => 'event_expired', 'next_attempt_at' => null]);
        $welcome->where('status', 'blocked')->whereHas('participant', fn ($query) => $query
            ->where('notification_status', Participant::ENABLED)->whereNotNull('messenger_id')->whereNull('chat_revoked_at')
            ->where(fn ($permission) => $permission->whereNotNull('chat_allowed_at')->orWhereNotNull('last_inbound_at')))
            ->update(['status' => 'pending', 'next_attempt_at' => now('UTC'), 'last_error' => null]);

        $expired = ClientMessage::query()->where('status', 'sending')->where('claimed_at', '<=', now('UTC')->subMinutes(3));
        (clone $expired)->whereHas('participant', fn ($query) => $query->where('provider', Provider::Telegram->value))
            ->update(['status' => 'unknown', 'last_error' => 'telegram_claim_expired', 'claimed_at' => null, 'next_attempt_at' => null]);
        (clone $expired)->where('attempts', '>=', 5)
            ->update(['status' => 'unknown', 'last_error' => 'vk_claim_expired', 'claimed_at' => null, 'next_attempt_at' => null]);
        $expired->update(['status' => 'pending', 'claimed_at' => null, 'next_attempt_at' => now('UTC')]);

        $deadline = hrtime(true) + 35_000_000_000;
        foreach ($this->dueMessages()->orderBy('next_attempt_at')->orderBy('id')->limit(100)->pluck('id') as $id) {
            if (hrtime(true) >= $deadline) {
                break;
            }
            $this->deliverDue($id, $afterGame);
        }
    }

    public function deliverDue(int $id, AfterGameMessages $afterGame): void
    {
        $claimed = $this->dueMessages()->whereKey($id)->update([
            'status' => 'sending', 'claimed_at' => now('UTC'), 'attempts' => DB::raw('attempts + 1'),
        ]);
        if ($claimed !== 1) {
            return;
        }

        $message = ClientMessage::query()->with([
            'participant', 'game', 'scenario', 'team', 'participation.websiteRegistration.participant',
            'participation.team.captainParticipant',
        ])->whereKey($id)->first();
        if ($message !== null) {
            $this->deliver($message, $afterGame);
        }
    }

    /** @return Builder<ClientMessage> */
    private function dueMessages(): Builder
    {
        return ClientMessage::query()->where('status', 'pending')->where('next_attempt_at', '<=', now('UTC'))
            ->when(! config('games.delivery_enabled'), fn (Builder $query) => $query->where('kind', '!=', 'after_game'));
    }

    private function deliver(ClientMessage $message, AfterGameMessages $afterGame): void
    {
        $participant = $message->participant;
        if ($participant === null) {
            return;
        }
        if ($message->kind === 'welcome' && ! $this->messenger->configured($participant->provider)) {
            $this->finish($message, 'pending', 'channel_configuration', 900);

            return;
        }
        if (($message->kind === 'campaign' && ($message->team?->captain_participant_id !== $participant->id || $message->team?->archived_at !== null))
            || (in_array($message->kind, [ClientMessage::GAME_NOTICE, ClientMessage::SUBSCRIBER_GAME_NOTICE], true)
                && ! GameNotices::stillEligible($message, $participant))
            || ($message->kind === 'after_game' && ! $afterGame->stillEligible($message))) {
            $this->finish($message, 'skipped', 'audience_changed');

            return;
        }
        if ($this->problem($participant, $message->kind) !== null) {
            $this->finish($message, 'blocked', 'channel_not_enabled');

            return;
        }

        ['status' => $status, 'reason' => $reason, 'delay' => $delay] = $this->messenger->send(
            $participant, $message, (string) $message->body, $message->photos[0]['path'] ?? null,
        );
        if ($status === 'blocked') {
            Participant::query()->whereKey($participant->id)
                ->where('messenger_id', $participant->messenger_id)
                ->where('last_inbound_at', $participant->getRawOriginal('last_inbound_at'))
                ->where('chat_allowed_at', $participant->getRawOriginal('chat_allowed_at'))
                ->update(['chat_revoked_at' => now('UTC')]);
        }
        if ($status === 'pending' && $message->attempts >= 5) {
            $status = 'failed';
        }
        $this->finish($message, $status, $reason, $delay);
    }

    private function finish(ClientMessage $message, string $status, ?string $reason, int $delay = 0): void
    {
        ClientMessage::query()->whereKey($message->id)->where('status', 'sending')
            ->where('claimed_at', $message->getRawOriginal('claimed_at'))->where('attempts', $message->attempts)
            ->update([
                'status' => $status, 'last_error' => $reason, 'claimed_at' => null,
                'sent_at' => $status === 'sent' ? now('UTC') : null,
                'next_attempt_at' => $status === 'pending' ? now('UTC')->addSeconds($delay) : null,
            ]);
    }
}
