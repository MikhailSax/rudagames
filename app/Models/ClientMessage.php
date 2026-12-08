<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ClientMessage extends Model
{
    protected $fillable = [
        'participant_id', 'game_id', 'team_id', 'participation_id', 'scenario_id', 'staff_id',
        'kind', 'event_key', 'body', 'photos', 'status', 'manual', 'occurred_at', 'scheduled_for', 'next_attempt_at',
    ];

    protected $casts = [
        'photos' => 'array',
        'manual' => 'boolean',
        'occurred_at' => 'datetime',
        'scheduled_for' => 'datetime',
        'next_attempt_at' => 'datetime',
        'sent_at' => 'datetime',
    ];

    public function participant(): BelongsTo
    {
        return $this->belongsTo(Participant::class);
    }

    public function participation(): BelongsTo
    {
        return $this->belongsTo(GameParticipation::class);
    }

    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    public function game(): BelongsTo
    {
        return $this->belongsTo(Game::class);
    }

    public function scenario(): BelongsTo
    {
        return $this->belongsTo(MessageScenario::class);
    }
}
