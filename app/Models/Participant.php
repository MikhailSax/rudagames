<?php

namespace App\Models;

use App\Services\ParticipantAuth\Provider;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;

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
        'last_inbound_at' => 'datetime',
        'chat_allowed_at' => 'datetime',
        'chat_revoked_at' => 'datetime',
        'support_requested_at' => 'datetime',
    ];

    public function notificationLabel(): string
    {
        return match ($this->notification_status) {
            self::ENABLED => 'Уведомления включены',
            self::AWAITING_CHANNEL => 'Завершите подключение мессенджера',
            self::DISABLED => 'Уведомления выключены',
            self::REVOKED => 'Мессенджер запретил сообщения',
            default => 'Уведомления не подключены',
        };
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
