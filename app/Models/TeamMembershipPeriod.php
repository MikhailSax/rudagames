<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class TeamMembershipPeriod extends Model
{
    public $timestamps = false;

    protected $fillable = ['team_id', 'participant_id', 'joined_at', 'left_at'];

    public function scopeDuringGame(Builder $query): void
    {
        $query->whereColumn('joined_at', '<=', 'games.played_at')
            ->where(fn (Builder $period) => $period->whereNull('left_at')->orWhereColumn('left_at', '>', 'games.played_at'));
    }

    public static function begin(Team $team, int $participantId): void
    {
        self::query()->firstOrCreate([
            'team_id' => $team->id,
            'participant_id' => $participantId,
            'left_at' => null,
        ], ['joined_at' => now(config('games.timezone'))->toDateTimeString()]);
    }

    public static function end(Team $team, ?int $participantId = null): void
    {
        self::query()->where('team_id', $team->id)->whereNull('left_at')
            ->when($participantId !== null, fn (Builder $period) => $period->where('participant_id', $participantId))
            ->update(['left_at' => now(config('games.timezone'))->toDateTimeString()]);
    }
}
