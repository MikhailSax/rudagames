<?php

namespace App\Services\RegistrationNotifications;

use App\Models\Participant;
use App\Models\RegistrationDelivery;
use App\Services\ParticipantAuth\Provider;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class NotificationChannel
{
    /** @return array{url: string, code: string}|null */
    public function connect(Participant $participant): ?array
    {
        $group = (string) config('services.participant_notifications.vk.group_id');
        $bot = (string) config('services.participant_notifications.telegram.bot_username');
        $chatUrl = match ($participant->provider) {
            Provider::Telegram => preg_match('/^[A-Za-z0-9_]+$/D', $bot) && $participant->messenger_id !== null
                && config('services.telegram.webhook_secret') && $bot === config('services.telegram.bot_username')
                ? "https://t.me/{$bot}" : null,
            Provider::VK => preg_match('/^[1-9][0-9]*$/D', $group) && config('services.participant_notifications.vk.callback_secret')
                ? "https://vk.me/club{$group}" : null,
        };

        if ($chatUrl === null) {
            return null;
        }

        $code = 'play_'.Str::random(32);
        $participant->forceFill([
            'notification_link_hash' => hash('sha256', $code),
            'notification_link_expires_at' => now()->addMinutes(15),
        ])->save();

        return ['url' => $participant->provider === Provider::Telegram ? $chatUrl.'?start='.$code : $chatUrl, 'code' => $code];
    }

    public function confirmLink(Provider $provider, string $code, string $sender, bool $vkWidget = false): void
    {
        if (! preg_match('/^play_[A-Za-z0-9]{32}$/D', $code) || ! preg_match('/^[1-9][0-9]{0,31}$/D', $sender)) {
            return;
        }

        DB::transaction(function () use ($provider, $code, $sender, $vkWidget): void {
            $participant = Participant::query()->where('provider', $provider->value)
                ->where('notification_link_hash', hash('sha256', $code))
                ->where('notification_link_expires_at', '>', now())
                ->lockForUpdate()->first();

            if ($participant === null || ($provider === Provider::Telegram && $participant->messenger_id !== $sender)
                || ($vkWidget && ($participant->messenger_id ?? $participant->provider_subject) !== $sender)) {
                return;
            }

            if (Participant::query()->where('provider', $provider->value)->where('id', '!=', $participant->id)
                ->where(fn ($query) => $query->where('messenger_id', $sender)
                    ->when($provider === Provider::VK, fn ($vk) => $vk->orWhere('provider_subject', $sender)))->exists()) {
                return;
            }

            $participant->forceFill(['messenger_id' => $sender, 'chat_allowed_at' => now('UTC'), 'chat_revoked_at' => null]);
            $this->setConsent($participant, true);
        }, attempts: 3);
    }

    public function setConsent(Participant $participant, bool $enabled): void
    {
        $participant->forceFill([
            'notification_status' => $enabled ? Participant::ENABLED : Participant::DISABLED,
            'notification_status_at' => now(),
            'notification_link_hash' => null,
            'notification_link_expires_at' => null,
        ])->save();

        if ($enabled) {
            RegistrationDelivery::query()->where('status', 'blocked')
                ->whereHas('registration', fn ($query) => $query->where('participant_id', $participant->id))
                ->update(['status' => 'pending', 'next_attempt_at' => now('UTC'), 'last_error' => null]);
        }
    }
}
