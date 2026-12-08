<?php

namespace App\Services;

use App\Models\Participant;
use App\Models\Team;
use App\Models\TeamDeletionRequest;
use App\Models\TeamMembershipPeriod;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class CaptainTeams
{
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
