<?php

namespace App\Services\TeamSegmentation;

use App\Models\Game;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class Attendance
{
    // Both branches of each UNION bind the team IDs. Keep batches small enough for Laravel's query inspector.
    public const TEAM_BATCH_SIZE = 100;

    /** @param list<int> $teamIds */
    public function history(array $teamIds, CarbonInterface $now): Collection
    {
        $participations = DB::table('game_participations as participation')
            ->join('games as game', 'game.id', '=', 'participation.game_id')
            ->whereNull('game.cancelled_at')->whereNull('game.deleted_at')
            ->where('game.played_at', '<=', Game::latestCompletedStart($now))
            ->where('participation.players_count', '>', 0)
            ->where(fn (Builder $query) => $query->whereNotNull('participation.report_confirmed_at')
                ->orWhere(fn (Builder $legacy) => $legacy->where('participation.legacy_attendance_verified', true)
                    ->whereNull('game.report_ready_at')));

        $direct = (clone $participations)->whereIn('participation.team_id', $teamIds)
            ->select('participation.team_id', 'game.id as game_id', 'game.played_at');
        $matched = (clone $participations)
            ->join('game_registrations as registration', 'registration.id', '=', 'participation.website_registration_id')
            ->whereColumn('registration.game_id', 'game.id')->whereNull('registration.cancelled_at')
            ->whereIn('registration.team_id', $teamIds)
            ->select('registration.team_id', 'game.id as game_id', 'game.played_at');

        return $direct->union($matched)->orderBy('played_at')->get()->groupBy('team_id');
    }

    /** @param list<int> $teamIds */
    public function upcoming(array $teamIds, CarbonInterface $now): Collection
    {
        $localNow = $now->avoidMutation()->setTimezone(config('games.timezone'))->toDateTimeString();
        $registrations = fn (string $table) => DB::table($table.' as registration')
            ->join('games as game', 'game.id', '=', 'registration.game_id')
            ->whereNull('game.cancelled_at')->whereNull('game.deleted_at')->whereNull('registration.cancelled_at')
            ->where('game.played_at', '>', $localNow)
            ->whereIn('registration.team_id', $teamIds)->select('registration.team_id');

        return $registrations('game_registrations')->union($registrations('ruda_registrations'))->get()->keyBy('team_id');
    }

    public static function utcStart(string $localStart): CarbonImmutable
    {
        return CarbonImmutable::parse($localStart, config('games.timezone'))->utc();
    }

    public static function elapsedBeyond(CarbonInterface $from, CarbonInterface $to, int $days): bool
    {
        return $from->diffInSeconds($to) > $days * 86400;
    }
}
