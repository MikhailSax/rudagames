<?php

namespace App\Models;

use App\Services\TeamSegmentation\RefreshTeams;
use App\Support\RussianPhone;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RudaRegistration extends Model
{
    protected $fillable = [
        'play_application_id',
        'ruda_event_day_id',
        'game_id',
        'team_id',
        'team_name',
        'registrant_name',
        'registrant_phone',
        'registrant_email',
        'captain_name',
        'captain_phone',
        'captain_email',
        'cancelled_at',
    ];

    protected $casts = ['cancelled_at' => 'datetime'];

    protected static function booted(): void
    {
        static::saved(fn (self $registration) => app(RefreshTeams::class)->registrationSaved($registration));
        static::deleted(fn (self $registration) => app(RefreshTeams::class)->afterCommit([$registration->team_id]));
    }

    public function smsPhone(): ?string
    {
        return RussianPhone::international($this->captain_phone)
            ?? RussianPhone::international($this->registrant_phone);
    }

    /** @return BelongsTo<Game, $this> */
    public function game(): BelongsTo
    {
        return $this->belongsTo(Game::class);
    }

    /** @return BelongsTo<Team, $this> */
    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }
}
