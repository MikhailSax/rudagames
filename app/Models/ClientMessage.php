<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** @property string|null $game_notice_revision */
class ClientMessage extends Model
{
    public const GAME_NOTICE = 'game_notice';

    public const SUBSCRIBER_GAME_NOTICE = 'subscriber_game_notice';

    public const STATUS_LABELS = [
        'processing' => 'Отправляется', 'stopped' => 'Остановлено',
        'sent' => 'Принято мессенджером',
        'pending' => 'В очереди',
        'sending' => 'Отправляется',
        'blocked' => 'Канал недоступен',
        'unknown' => 'Результат не подтверждён',
        'failed' => 'Ошибка отправки',
        'skipped' => 'Пропущено',
    ];

    protected $fillable = [
        'participant_id', 'game_id', 'team_id', 'participation_id', 'scenario_id', 'staff_id',
        'kind', 'event_key', 'body', 'photos', 'status', 'manual', 'occurred_at', 'scheduled_for', 'next_attempt_at', 'game_notice_revision',
    ];

    protected $casts = [
        'photos' => 'array',
        'manual' => 'boolean',
        'occurred_at' => 'datetime',
        'scheduled_for' => 'datetime',
        'next_attempt_at' => 'datetime',
        'sent_at' => 'datetime',
    ];

    public function statusLabel(): string
    {
        return self::STATUS_LABELS[$this->status] ?? $this->status;
    }

    /** @return BelongsTo<Participant, $this> */
    public function participant(): BelongsTo
    {
        return $this->belongsTo(Participant::class);
    }

    /** @return BelongsTo<GameParticipation, $this> */
    public function participation(): BelongsTo
    {
        return $this->belongsTo(GameParticipation::class);
    }

    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    /** @return BelongsTo<Game, $this> */
    /** @return BelongsTo<Game, $this> */
    public function game(): BelongsTo
    {
        return $this->belongsTo(Game::class);
    }

    /** @return BelongsTo<MessageScenario, $this> */
    public function scenario(): BelongsTo
    {
        return $this->belongsTo(MessageScenario::class);
    }
}
