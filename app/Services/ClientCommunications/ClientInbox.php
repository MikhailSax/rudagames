<?php

namespace App\Services\ClientCommunications;

use App\Models\Game;
use App\Models\Participant;
use App\Services\ParticipantAuth\Provider;
use App\Services\RegistrationNotifications\NotificationChannel;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class ClientInbox
{
    public function __construct(private NotificationChannel $notifications) {}

    public function login(Provider $provider, array $identity): Participant
    {
        return DB::transaction(function () use ($provider, $identity): Participant {
            $identifiers = ['provider' => $provider->value, 'provider_subject' => $identity['provider_subject']];
            $participant = Participant::query()->where($identifiers)->lockForUpdate()->first();
            $sender = $identity['messenger_id'];
            if ($participant === null && $provider === Provider::Telegram && $sender !== null) {
                $participant = Participant::query()->where('provider', $provider->value)
                    ->where('provider_subject', 'chat:'.$sender)->lockForUpdate()->first();
            }

            $contact = array_filter(['name' => $identity['name'], 'messenger_id' => $sender], fn ($value) => $value !== null);
            if ($participant === null) {
                return Participant::query()->firstOrCreate($identifiers, $contact);
            }

            $participant->fill($identifiers + $contact)->save();

            return $participant;
        }, attempts: 3);
    }

    public function receive(Provider $provider, string $sender, string $messageId, string $body, array $photos = [], ?int $timestamp = null): void
    {
        if ($body === '' && $photos === []) {
            return;
        }

        DB::transaction(function () use ($provider, $sender, $messageId, $body, $photos, $timestamp): void {
            $participant = $this->bySender($provider, $sender);
            if ($participant === null) {
                return;
            }

            $time = $timestamp !== null && $timestamp > 0
                ? Carbon::createFromTimestamp(min($timestamp, now()->timestamp), 'UTC') : now('UTC');
            $gameId = $participant->support_requested_at?->lte($time) ? $participant->support_game_id : null;
            $message = $participant->clientMessages()->firstOrCreate(
                ['event_key' => "in:{$provider->value}:{$sender}:{$messageId}"],
                ['kind' => 'incoming', 'status' => 'received', 'body' => $body !== '' ? $body : null, 'photos' => $photos,
                    'occurred_at' => $time, 'game_id' => $gameId],
            );
            if ($message->wasRecentlyCreated) {
                if ($gameId !== null) {
                    $participant->forceFill(['support_game_id' => null, 'support_requested_at' => null]);
                }
                $participant->forceFill([
                    'messenger_id' => $sender,
                    'last_inbound_at' => $participant->last_inbound_at?->gt($time) ? $participant->last_inbound_at : $time,
                    'chat_revoked_at' => $participant->chat_revoked_at?->gt($time) ? $participant->chat_revoked_at : null,
                ]);
                $this->saveMessengerState($participant);
            }
        }, attempts: 3);
    }

    public function setPermission(Provider $provider, string $sender, bool $allowed): void
    {
        DB::transaction(function () use ($provider, $sender, $allowed): void {
            $participant = $this->bySender($provider, $sender);
            if ($participant === null) {
                return;
            }

            $participant->forceFill([
                'messenger_id' => $sender,
                'chat_allowed_at' => $allowed ? now('UTC') : null,
                'chat_revoked_at' => $allowed ? null : now('UTC'),
            ]);
            $this->saveMessengerState($participant);
        }, attempts: 3);
    }

    private function saveMessengerState(Participant $participant): void
    {
        if ($participant->notification_status === Participant::AWAITING_CHANNEL && $participant->hasAvailableMessengerChat()) {
            $this->notifications->setConsent($participant, true);

            return;
        }

        $participant->save();
    }

    private function bySender(Provider $provider, string $sender): ?Participant
    {
        $contact = Participant::query()->where('provider', $provider->value)->where('messenger_id', $sender)
            ->orderBy('id')->lockForUpdate()->first();
        if ($contact !== null) {
            return $contact;
        }

        $subject = $provider === Provider::Telegram ? 'chat:'.$sender : $sender;
        $contact = Participant::query()->firstOrCreate(
            ['provider' => $provider->value, 'provider_subject' => $subject], ['messenger_id' => $sender],
        );
        $contact = Participant::query()->lockForUpdate()->findOrFail($contact->id);

        return $contact->messenger_id === null || $contact->messenger_id === $sender ? $contact : null;
    }

    public function organizerUrl(Participant $participant, Game $game): ?string
    {
        $bot = (string) config('services.participant_notifications.telegram.bot_username');
        $group = (string) config('services.participant_notifications.vk.group_id');
        $url = match ($participant->provider) {
            Provider::Telegram => preg_match('/^[A-Za-z0-9_]+$/D', $bot)
                && $bot === config('services.telegram.bot_username')
                && config('services.telegram.webhook_secret')
                ? "https://t.me/{$bot}?start=organizer" : null,
            Provider::VK => preg_match('/^[1-9][0-9]*$/D', $group)
                && config('services.participant_notifications.vk.callback_secret')
                ? "https://vk.me/club{$group}" : null,
        };
        if ($url !== null) {
            $participant->forceFill(['support_game_id' => $game->id, 'support_requested_at' => now('UTC')])->save();
        }

        return $url;
    }
}
