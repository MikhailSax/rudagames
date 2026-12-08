<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TeamAccessRequest extends Model
{
    public const CLAIM = 'claim';

    public const JOIN = 'join';

    public const TRANSFER = 'transfer';

    public const APPROVED = 'approved';

    public const DECLINED = 'declined';

    protected $fillable = [
        'team_id', 'participant_id', 'kind', 'team_name', 'name_key', 'explanation', 'decision',
        'decision_note', 'reviewed_by', 'reviewed_by_captain', 'game_id',
    ];

    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    public function participant(): BelongsTo
    {
        return $this->belongsTo(Participant::class);
    }

    public function game(): BelongsTo
    {
        return $this->belongsTo(Game::class);
    }

    public function scopePending(Builder $query): void
    {
        $query->whereNull('decision');
    }
}
