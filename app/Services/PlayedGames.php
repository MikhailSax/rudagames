<?php

namespace App\Services;

use App\Models\Game;
use App\Models\GameParticipation;
use App\Models\Participant;
use App\Models\TeamMembershipPeriod;
use Illuminate\Database\Eloquent\Builder;

class PlayedGames
{
    public function covers(Game $game): bool
    {
        $start = config('games.feedback_starts_at');

        return filled($start) && $game->localStart()->toDateTimeString() >= $start;
    }

    public function forPlayer(Participant $participant): Builder
    {
        return GameParticipation::query()->select('game_participations.*')
            ->join('games', 'games.id', '=', 'game_participations.game_id')
            ->whereNotNull('game_participations.report_confirmed_at')->where('players_count', '>', 0)
            ->whereNotNull('games.report_ready_at')->whereNull('games.cancelled_at')
            ->where('games.played_at', '<=', now(config('games.timezone'))->toDateTimeString())
            ->when(filled(config('games.feedback_starts_at')),
                fn (Builder $query) => $query->where('games.played_at', '>=', config('games.feedback_starts_at')),
                fn (Builder $query) => $query->whereRaw('1 = 0'))
            ->whereExists(TeamMembershipPeriod::query()->selectRaw('1')->duringGame()
                ->whereColumn('team_membership_periods.team_id', 'game_participations.team_id')
                ->where('team_membership_periods.participant_id', $participant->id));
    }

    public function participants(Game $game, GameParticipation $row): Builder
    {
        return Participant::query()->whereIn('id', TeamMembershipPeriod::query()
            ->crossJoin('games')
            ->where('games.id', $game->id)->where('team_id', $row->team_id)
            ->duringGame()->select('participant_id'));
    }
}
