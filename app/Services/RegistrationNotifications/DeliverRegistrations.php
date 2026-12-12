<?php

namespace App\Services\RegistrationNotifications;

use App\Models\Game;
use App\Models\GameRegistration;
use App\Models\MessageScenario;
use App\Models\Participant;
use App\Models\RegistrationDelivery;
use App\Services\ParticipantAuth\Provider;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class DeliverRegistrations
{
    private const MAX_ATTEMPTS = 5;

    public function __construct(private Messenger $messenger) {}

    public function queueConfirmations(GameRegistration $registration): void
    {
        $recipients = $registration->messageRecipients();
        foreach (MessageScenario::query()->where('event', MessageScenario::CONFIRMATION)->where('enabled', true)->get() as $scenario) {
            foreach ($recipients as $recipient) {
                $this->queue($registration, $scenario, $registration->registered_at ?? $registration->created_at, $recipient);
            }
        }
    }

    public function queueReminders(GameRegistration $registration): void
    {
        $scenarios = MessageScenario::query()->where('event', MessageScenario::REMINDER)->where('enabled', true)->get();
        $this->queueScheduledReminders($registration, $scenarios, includeFuture: true);
    }

    public function rescheduleReminders(Game $game): void
    {
        RegistrationDelivery::query()->where('type', RegistrationDelivery::REMINDER)
            ->whereIn('status', ['pending', 'blocked'])
            ->whereHas('registration', fn ($query) => $query->where('game_id', $game->id))
            ->update(['status' => 'skipped', 'last_error' => $game->cancelled_at === null ? 'event_changed' : 'event_cancelled',
                'next_attempt_at' => null, 'message_text' => null]);

        if ($game->isOpenForRegistration()) {
            $scenarios = MessageScenario::query()->where('event', MessageScenario::REMINDER)->where('enabled', true)->get();
            $game->activeWebsiteRegistrations()->with(['participant', 'team.captainParticipant'])
                ->chunkById(200, function ($registrations) use ($game, $scenarios): void {
                    foreach ($registrations as $registration) {
                        $registration->setRelation('game', $game);
                        $this->queueScheduledReminders($registration, $scenarios, includeFuture: true);
                    }
                });
        }
    }

    /** @param iterable<MessageScenario> $scenarios */
    private function queueScheduledReminders(GameRegistration $registration, iterable $scenarios, bool $includeFuture = false): void
    {
        foreach ($scenarios as $scenario) {
            $due = $scenario->scheduledAt($registration->game, $registration);
            if ($due === null || ! $this->reminderApplies($registration, $scenario, $due)
                || (! $includeFuture && now('UTC')->lt($due))) {
                continue;
            }

            foreach ($registration->messageRecipients() as $recipient) {
                $this->queue($registration, $scenario, $due, $recipient);
            }
        }
    }

    public function run(): void
    {
        $this->recoverClaims();
        $this->resumeDeliveries();
        $scenarios = MessageScenario::query()->where('event', MessageScenario::REMINDER)->where('enabled', true)->get();
        if ($scenarios->isNotEmpty()) {
            GameRegistration::query()->whereNull('cancelled_at')
                ->whereHas('game', fn (Builder $game) => $game->whereNull('cancelled_at')->upcoming())
                ->with(['game', 'participant', 'team.captainParticipant'])->chunkById(200, function ($registrations) use ($scenarios): void {
                    foreach ($registrations as $registration) {
                        $this->queueScheduledReminders($registration, $scenarios);
                    }
                });
        }

        $deadline = hrtime(true) + 35_000_000_000;
        $dueIds = RegistrationDelivery::query()->where('status', 'pending')->where('next_attempt_at', '<=', now('UTC'))
            ->orderBy('next_attempt_at')->orderBy('id')->limit(100)->pluck('id');

        foreach ($dueIds as $id) {
            if (hrtime(true) >= $deadline) {
                break;
            }

            $claim = RegistrationDelivery::query()->whereKey($id)->where('status', 'pending')->where('next_attempt_at', '<=', now('UTC'))
                ->update(['status' => 'sending', 'claimed_at' => now('UTC'), 'attempts' => DB::raw('attempts + 1')]);

            if ($claim === 1) {
                $delivery = RegistrationDelivery::query()->with([
                    'registration.game.venueRecord', 'registration.participant', 'registration.team.captainParticipant', 'recipient', 'scenario',
                ])->find($id);
                if ($delivery !== null) {
                    $this->deliver($delivery);
                }
            }
        }
    }

    private function queue(GameRegistration $registration, MessageScenario $scenario, CarbonInterface $due, Participant $recipient): void
    {
        $delivery = $registration->deliveries()->firstOrCreate(
            ['event_key' => $this->eventKey($registration, $scenario, $recipient)],
            ['type' => $scenario->event, 'scenario_id' => $scenario->id, 'registration_revision' => $registration->revision,
                'scheduled_for' => $due, 'next_attempt_at' => $due, 'recipient_id' => $recipient->id],
        );

        RegistrationDelivery::query()->whereKey($delivery->id)->where('status', 'skipped')
            ->whereIn('last_error', ['event_cancelled', 'event_changed', 'scenario_disabled'])
            ->update(['status' => 'pending', 'scheduled_for' => $due, 'next_attempt_at' => $due, 'last_error' => null, 'message_text' => null]);

        if ($scenario->event === MessageScenario::REMINDER && ! $delivery->scheduled_for?->equalTo($due)) {
            RegistrationDelivery::query()->whereKey($delivery->id)->where('status', 'pending')
                ->where(fn (Builder $query) => $query->whereNull('scheduled_for')->orWhere('scheduled_for', '!=', $due))
                ->update(['scheduled_for' => $due, 'next_attempt_at' => $due, 'message_text' => null]);
        }
    }

    private function eventKey(GameRegistration $registration, MessageScenario $scenario, Participant $recipient): string
    {
        $key = $scenario->default_key ? "{$scenario->default_key}:{$registration->id}" : "scenario:{$scenario->id}:{$registration->id}";
        if ($registration->revision > 1) {
            $key .= ":v{$registration->revision}";
        }
        if ($registration->participant_id !== $recipient->id) {
            $key .= ":p{$recipient->id}";
        }
        if ($scenario->event === MessageScenario::REMINDER) {
            $key .= ':'.$registration->game->localStart()->toDateString();
        }

        return $key;
    }

    private function reminderApplies(GameRegistration $registration, MessageScenario $scenario, CarbonInterface $due): bool
    {
        $registered = $registration->registered_at ?? $registration->created_at;
        $now = now('UTC');

        $start = $registration->game->localStart();

        return $registered->lt($due) && $due->lt($start) && $now->lt($start)
            && (! $scenario->isStandardReminder() || $now->lt($due)
                || $now->setTimezone(config('games.timezone'))->isSameDay($due->copy()->setTimezone(config('games.timezone'))));
    }

    private function resumeDeliveries(): void
    {
        RegistrationDelivery::query()->where('status', 'blocked')->where('last_error', 'channel_not_enabled')
            ->where(fn (Builder $delivery) => $this->whereRecipient($delivery, fn (Builder $query) => $query
                ->where('notification_status', Participant::ENABLED)->whereNotNull('messenger_id')->whereNull('chat_revoked_at')
                ->where(fn (Builder $chat) => $chat->whereNotNull('last_inbound_at')->orWhereNotNull('chat_allowed_at'))))
            ->update(['status' => 'pending', 'next_attempt_at' => now('UTC'), 'last_error' => null]);

        RegistrationDelivery::query()->where('status', 'skipped')->where('type', RegistrationDelivery::CONFIRMATION)
            ->where(fn (Builder $query) => $query->where('last_error', 'event_cancelled')
                ->orWhere(fn (Builder $row) => $row->where('last_error', 'scenario_disabled')
                    ->whereHas('scenario', fn (Builder $item) => $item->where('enabled', true))))
            ->whereHas('registration', fn (Builder $query) => $query->whereNull('cancelled_at')
                ->whereColumn('game_registrations.revision', 'registration_deliveries.registration_revision')
                ->whereHas('game', fn (Builder $game) => $game->whereNull('cancelled_at')->upcoming()))
            ->update(['status' => 'pending', 'next_attempt_at' => now('UTC'), 'last_error' => null]);
    }

    private function deliver(RegistrationDelivery $delivery): void
    {
        $registration = $delivery->registration;
        $game = $registration->game;
        $participant = $delivery->recipient ?? $registration->participant;
        $scenario = $delivery->scenario ?? MessageScenario::query()->where('default_key', $delivery->type)->first();

        if ($registration->revision !== $delivery->registration_revision || $registration->cancelled_at !== null || $game->cancelled_at !== null) {
            $this->finish($delivery, 'skipped', 'event_cancelled');

            return;
        }

        if (! $game->isUpcoming() || $scenario === null || ! $scenario->enabled || $scenario->event !== $delivery->type) {
            $this->finish($delivery, 'skipped', ! $game->isUpcoming() ? 'event_expired' : 'scenario_disabled');

            return;
        }
        if ($participant === null || ! $registration->messageRecipients()->contains('id', $participant->id)) {
            $this->finish($delivery, 'skipped', 'audience_changed');

            return;
        }

        if ($delivery->type === RegistrationDelivery::REMINDER) {
            $due = $scenario->scheduledAt($game, $registration);
            if ($due === null || $delivery->event_key !== $this->eventKey($registration, $scenario, $participant)
                || ! $this->reminderApplies($registration, $scenario, $due)) {
                $this->finish($delivery, 'skipped', 'event_changed');

                return;
            }
            if (now('UTC')->lt($due)) {
                $delivery->forceFill(['scheduled_for' => $due, 'message_text' => null])->save();
                $this->finish($delivery, 'pending', null, (int) now('UTC')->diffInSeconds($due));

                return;
            }
        }

        if (! $participant->canReceiveGameMessages()) {
            $this->finish($delivery, 'blocked', 'channel_not_enabled');

            return;
        }

        $body = $scenario->renderMessage($game, $registration->team_name, $registration);
        $delivery->forceFill(['message_text' => $body])->save();
        ['status' => $status, 'reason' => $reason, 'delay' => $delay] = $this->messenger->send($participant, $delivery, $body);

        if ($status === 'blocked') {
            Participant::query()->whereKey($participant->id)
                ->where('notification_status', Participant::ENABLED)
                ->where('notification_status_at', $participant->getRawOriginal('notification_status_at'))
                ->where('messenger_id', $participant->messenger_id)
                ->where('chat_allowed_at', $participant->getRawOriginal('chat_allowed_at'))
                ->where('last_inbound_at', $participant->getRawOriginal('last_inbound_at'))
                ->update(['chat_revoked_at' => now('UTC')]);
        }

        if ($status === 'pending' && $delivery->attempts >= self::MAX_ATTEMPTS && ! str_ends_with((string) $reason, '_configuration')) {
            $status = 'failed';
        }

        $this->finish($delivery, $status, $reason, $delay);
    }

    private function finish(RegistrationDelivery $delivery, string $status, ?string $reason, int $delay = 0): void
    {
        $values = [
            'status' => $status,
            'last_error' => $reason,
            'next_attempt_at' => $status === 'pending' ? now('UTC')->addSeconds($delay) : null,
            'claimed_at' => null,
            'sent_at' => $status === 'sent' ? now('UTC') : null,
        ];
        if ($status === 'blocked' || str_ends_with((string) $reason, '_configuration')) {
            $values['attempts'] = max(0, $delivery->attempts - 1);
        }

        RegistrationDelivery::query()->whereKey($delivery->id)->where('status', 'sending')
            ->where('attempts', $delivery->attempts)->where('claimed_at', $delivery->getRawOriginal('claimed_at'))
            ->update($values);
    }

    private function recoverClaims(): void
    {
        $expired = RegistrationDelivery::query()->where('status', 'sending')->where('claimed_at', '<=', now('UTC')->subMinutes(3));
        $telegram = (clone $expired)->where(fn (Builder $delivery) => $this->whereRecipient(
            $delivery, fn (Builder $query) => $query->where('provider', Provider::Telegram->value),
        ));
        $telegram->update(['status' => 'unknown', 'last_error' => 'telegram_claim_expired', 'claimed_at' => null, 'next_attempt_at' => null]);

        (clone $expired)->where('attempts', '>=', self::MAX_ATTEMPTS)
            ->update(['status' => 'unknown', 'last_error' => 'vk_claim_expired', 'claimed_at' => null, 'next_attempt_at' => null]);

        $expired->update(['status' => 'pending', 'last_error' => 'vk_claim_expired', 'claimed_at' => null, 'next_attempt_at' => now('UTC')]);
    }

    private function whereRecipient(Builder $delivery, callable $condition): void
    {
        $delivery->whereHas('recipient', $condition)->orWhere(fn (Builder $legacy) => $legacy
            ->whereNull('recipient_id')->whereHas('registration.participant', $condition));
    }
}
