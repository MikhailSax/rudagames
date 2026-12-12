<?php

namespace App\Models;

use App\Services\ParticipantAuth\Provider;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;

/** @property string $provider_subject */
class Participant extends Authenticatable
{
    public const UNCONFIRMED = 'unconfirmed';

    public const AWAITING_CHANNEL = 'awaiting_channel';

    public const ENABLED = 'enabled';

    public const DISABLED = 'disabled';

    public const REVOKED = 'revoked';

    protected $fillable = ['provider', 'provider_subject', 'name', 'messenger_id', 'phone'];

    protected $attributes = ['notification_status' => self::UNCONFIRMED];

    protected $hidden = ['provider_subject', 'messenger_id', 'notification_link_hash'];

    protected $casts = [
        'provider' => Provider::class,
        'notification_status_at' => 'datetime',
        'marketing_consent_at' => 'datetime',
        'marketing_declined_at' => 'datetime',
        'marketing_revoked_at' => 'datetime',
        'last_inbound_at' => 'datetime',
        'chat_allowed_at' => 'datetime',
        'chat_revoked_at' => 'datetime',
        'support_requested_at' => 'datetime',
    ];

    public function notificationLabel(): string
    {
        if ($this->chat_revoked_at !== null) {
            return 'Мессенджер запретил сообщения';
        }

        return match ($this->notification_status) {
            self::ENABLED => $this->hasAvailableMessengerChat() ? 'Уведомления включены · чат доступен' : 'Ожидается подключение чата',
            self::AWAITING_CHANNEL => 'Завершите подключение мессенджера',
            self::DISABLED => 'Уведомления выключены',
            self::REVOKED => $this->hasAvailableMessengerChat() ? 'Чат доступен · уведомления не включены' : 'Мессенджер запретил сообщения',
            default => $this->hasAvailableMessengerChat() ? 'Чат доступен · уведомления не включены' : 'Ожидается подключение чата',
        };
    }

    public function marketingDefault(): bool
    {
        return $this->marketing_consent_at !== null
            || ($this->marketing_declined_at === null && $this->marketing_revoked_at === null);
    }

    public function setMarketingChoice(bool $enabled): void
    {
        if ($enabled) {
            $this->marketing_consent_at ??= now('UTC');
        } else {
            $this->marketing_declined_at ??= now('UTC');
            if ($this->marketing_consent_at !== null) {
                $this->marketing_revoked_at = now('UTC');
                $this->marketing_consent_at = null;
            }
        }
    }

    public function marketingLabel(): string
    {
        if ($this->marketing_consent_at !== null) {
            return 'Подписан на анонсы';
        }

        return $this->marketing_revoked_at === null ? 'Согласия на анонсы нет'
            : 'Подписка отозвана '.$this->marketing_revoked_at->copy()->setTimezone(config('games.timezone'))->format('d.m.Y H:i');
    }

    public function canReceiveGameMessages(): bool
    {
        return $this->notification_status === self::ENABLED && $this->hasAvailableMessengerChat();
    }

    public function needsNotificationChoice(): bool
    {
        return $this->notification_status === self::UNCONFIRMED;
    }

    public function hasAvailableMessengerChat(): bool
    {
        return $this->messenger_id !== null && $this->chat_revoked_at === null
            && ($this->chat_allowed_at !== null || $this->last_inbound_at !== null);
    }

    /** @return BelongsTo<Player, $this> */
    public function player(): BelongsTo
    {
        return $this->belongsTo(Player::class);
    }

    /** @return HasMany<GameRegistration, $this> */
    public function registrations(): HasMany
    {
        return $this->hasMany(GameRegistration::class);
    }

    public function teams(): HasMany
    {
        return $this->hasMany(Team::class, 'captain_participant_id');
    }

    public function clientMessages(): HasMany
    {
        return $this->hasMany(ClientMessage::class);
    }
}
