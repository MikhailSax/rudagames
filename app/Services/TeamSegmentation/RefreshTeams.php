<?php

namespace App\Services\TeamSegmentation;

use App\Models\Game;
use App\Models\Team;
use App\Models\TeamSegmentationRule;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Throwable;

class RefreshTeams
{
    public function __construct(private Profiles $profiles) {}

    public function registrationSaved(Model $registration): void
    {
        if ($registration->wasRecentlyCreated || $registration->wasChanged(['cancelled_at', 'team_id', 'game_id'])) {
            $this->afterCommit([$registration->team_id, $registration->getOriginal('team_id')]);
        }
    }

    public function gameTeams(Game $game): array
    {
        return $game->participations()->pluck('team_id')
            ->merge($game->websiteRegistrations()->whereNotNull('team_id')->pluck('team_id'))
            ->merge($game->rudaRegistrations()->whereNotNull('team_id')->pluck('team_id'))
            ->unique()->values()->all();
    }

    public function afterCommit(array $teamIds): void
    {
        $teamIds = array_values(array_unique(array_filter($teamIds)));
        if ($teamIds === []) {
            return;
        }

        DB::afterCommit(function () use ($teamIds) {
            try {
                $this->profiles->withRules(function (TeamSegmentationRule $rules) use ($teamIds) {
                    if ($rules->version > 0) {
                        $this->profiles->persist(Team::query()->whereIntegerInRaw('id', $teamIds), $rules, now());
                    }
                });
            } catch (Throwable $error) {
                report($error);
            }
        });
    }
}
