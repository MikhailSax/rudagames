<?php

namespace App\Services;

use App\Models\GameRegistration;
use App\Models\Participant;
use App\Models\Team;
use App\Models\TeamDeletionRequest;
use App\Models\TeamMembershipPeriod;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class CaptainTeams
{
    public function rename(Participant $captain, int $teamId, string $name): void
    {
        DB::transaction(function () use ($captain, $teamId, $name): void {
            $team = $captain->teams()->active()->lockForUpdate()->findOrFail($teamId);
            if ($team->current_name === $name) {
                return;
            }

            $team->update(['current_name' => $name]);

            $registrations = GameRegistration::query()->whereBelongsTo($team)
                ->whereHas('game', fn ($game) => $game->upcoming())
                ->lockForUpdate()->get();

            foreach ($registrations as $registration) {
                if ($registration->team_name === $name) {
                    continue;
                }

                $previousNames = [...($registration->previous_team_names ?? []), $registration->team_name];
                $registration->forceFill([
                    'team_name' => $name,
                    'previous_team_names' => array_values(array_unique($previousNames)),
                ])->save();
            }
        }, attempts: 3);
    }

    public function requestDeletion(Participant $captain, int $teamId): bool
    {
        return DB::transaction(function () use ($captain, $teamId): bool {
            $team = $captain->teams()->lockForUpdate()->findOrFail($teamId);
            if ($team->archived_at !== null) {
                return false;
            }

            $team->deletionRequests()->firstOrCreate(['decision' => null]);

            return true;
        }, attempts: 3);
    }

    public function reviewDeletion(int $requestId, User $staff, bool $approve): bool
    {
        return DB::transaction(function () use ($requestId, $staff, $approve): bool {
            $request = TeamDeletionRequest::query()->findOrFail($requestId);
            $team = Team::query()->lockForUpdate()->findOrFail($request->team_id);
            $request = $team->deletionRequests()->lockForUpdate()->findOrFail($requestId);
            if ($request->decision !== null) {
                return false;
            }

            $time = now();
            if ($approve) {
                $team->forceFill(['archived_at' => $time])->save();
                TeamMembershipPeriod::end($team);
            }
            $request->forceFill([
                'decision' => $approve ? TeamDeletionRequest::APPROVED : TeamDeletionRequest::DECLINED,
                'reviewed_at' => $time,
                'reviewed_by' => $staff->id,
            ])->save();

            return true;
        }, attempts: 3);
    }
}
