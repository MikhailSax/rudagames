<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RegistrationDelivery extends Model
{
    public const CONFIRMATION = 'confirmation';

    public const REMINDER = 'reminder';

    protected $fillable = ['type', 'event_key', 'next_attempt_at', 'scenario_id', 'registration_revision', 'scheduled_for', 'recipient_id'];

    protected $casts = [
        'next_attempt_at' => 'datetime',
        'claimed_at' => 'datetime',
        'sent_at' => 'datetime',
        'scheduled_for' => 'datetime',
    ];

    /** @return BelongsTo<GameRegistration, $this> */
    public function registration(): BelongsTo
    {
        return $this->belongsTo(GameRegistration::class);
    }

    /** @return BelongsTo<MessageScenario, $this> */
    public function scenario(): BelongsTo
    {
        return $this->belongsTo(MessageScenario::class);
    }

    /** @return BelongsTo<Participant, $this> */
    public function recipient(): BelongsTo
    {
        return $this->belongsTo(Participant::class, 'recipient_id');
    }

    public function statusLabel(): string
    {
        return match ($this->status) {
            'sent' => 'Принято мессенджером',
            'blocked' => 'Канал недоступен',
            'failed' => 'Ошибка доставки',
            'unknown' => 'Результат не подтверждён',
            'skipped' => 'Отправка пропущена',
            default => 'Ожидает отправки',
        };
    }
}
