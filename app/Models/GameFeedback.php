<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class GameFeedback extends Model
{
    protected $table = 'game_feedback';

    protected $fillable = ['game_id', 'team_id', 'participant_id', 'rating', 'comment', 'processed_at', 'edited', 'needs_reply'];

    protected $casts = ['rating' => 'integer', 'edited' => 'boolean', 'processed_at' => 'datetime', 'needs_reply' => 'boolean'];

    public function game(): BelongsTo
    {
        return $this->belongsTo(Game::class);
    }

    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    /** @return BelongsTo<Participant, $this> */
    public function participant(): BelongsTo
    {
        return $this->belongsTo(Participant::class);
    }
}
