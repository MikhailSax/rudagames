<?php

namespace App\Services;

use App\Models\Participant;
use App\Models\Team;
use App\Models\TeamAccessRequest;
use App\Models\TeamMembershipPeriod;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class TeamAccess
{
    public function request(Participant $participant, array $data): void
    {
        DB::transaction(function () use ($participant, $data): void {
            $claim = $data['kind'] === TeamAccessRequest::CLAIM;
            $team = Team::query()->active()->matchingName($data['name'])
                ->when($claim, fn ($query) => $query->whereNull('captain_participant_id'),
                    fn ($query) => $query->whereNotNull('captain_participant_id')->whereKey($data['team_id']))
                ->orderBy('id')->lockForUpdate()->first();

            if ($team === null || $team->hasParticipant($participant, lock: true)) {
                throw ValidationException::withMessages(['name' => 'Доступ к этой команде уже изменился. Проверьте название и попробуйте снова.']);
            }

            $pending = TeamAccessRequest::query()->pending()->lockForUpdate()->firstOrCreate([
                'participant_id' => $participant->id,
                'kind' => $data['kind'],
                'name_key' => Team::nameFingerprint($data['name']),
            ] + ($claim ? [] : ['team_id' => $team->id]), [
                'team_id' => $team->id,
                'team_name' => $team->current_name,
                'explanation' => $data['explanation'] ?? null,
                'game_id' => $data['game_id'] ?? null,
            ]);

            if (! $claim && $pending->wasRecentlyCreated) {
                $this->notify($team->captainParticipant, $team, "join:{$pending->id}",
                    "Новый запрос на вступление в команду «{$team->current_name}».");
            }
        }, attempts: 3);
    }

    public function reviewClaim(int $requestId, User $staff, ?int $teamId, ?string $note): bool
    {
        $access = TeamAccessRequest::query()->where('kind', TeamAccessRequest::CLAIM)->findOrFail($requestId);

        return DB::transaction(function () use ($access, $staff, $teamId, $note): bool {
            $team = $teamId === null ? null : Team::query()->active()->whereNull('captain_participant_id')
                ->matchingName($access->team_name)->lockForUpdate()->find($teamId);
            $access = TeamAccessRequest::query()->lockForUpdate()->findOrFail($access->id);
            if ($access->decision !== null) {
                return false;
            }
            if ($teamId !== null && $team === null) {
                throw ValidationException::withMessages(['claimTeam' => 'Выберите подходящую команду без капитана.']);
            }

            if ($team !== null) {
                $this->assignCaptain($team, $access->participant);
            }
            $access->update([
                'team_id' => $team?->id ?? $access->team_id,
                'decision' => $team === null ? TeamAccessRequest::DECLINED : TeamAccessRequest::APPROVED,
                'decision_note' => $note,
                'reviewed_by' => $staff->id,
            ]);
            $this->notifyDecision($access);

            return true;
        }, attempts: 3);
    }

    public function reviewJoin(TeamAccessRequest $access, Participant $captain, bool $approve): bool
    {
        abort_unless($access->kind === TeamAccessRequest::JOIN, 404);

        return DB::transaction(function () use ($access, $captain, $approve): bool {
            $team = Team::query()->active()->lockForUpdate()->findOrFail($access->team_id);
            abort_unless($team->captain_participant_id === $captain->id, 404);
            $access = TeamAccessRequest::query()->lockForUpdate()->findOrFail($access->id);
            if ($access->decision !== null) {
                return false;
            }

            if ($approve && $access->participant_id !== $captain->id) {
                $team->members()->syncWithoutDetaching([$access->participant_id]);
                TeamMembershipPeriod::begin($team, $access->participant_id);
            }
            $access->update([
                'decision' => $approve ? TeamAccessRequest::APPROVED : TeamAccessRequest::DECLINED,
                'reviewed_by_captain' => $captain->id,
            ]);
            $this->notifyDecision($access);

            return true;
        }, attempts: 3);
    }

    public function removeMember(Team $team, Participant $actor, int $memberId): void
    {
        DB::transaction(function () use ($team, $actor, $memberId): void {
            $team = Team::query()->active()->lockForUpdate()->findOrFail($team->id);
            abort_unless($actor->id === $memberId || $actor->id === $team->captain_participant_id, 404);
            abort_if($memberId === $team->captain_participant_id, 404);
            abort_unless($team->members()->detach($memberId) === 1, 404);
            TeamMembershipPeriod::end($team, $memberId);
        }, attempts: 3);
    }

    public function transferCaptain(int $teamId, int $memberId, User $staff): void
    {
        DB::transaction(function () use ($teamId, $memberId, $staff): void {
            $team = Team::query()->active()->whereNotNull('captain_participant_id')->lockForUpdate()->findOrFail($teamId);
            $join = $team->accessRequests()->pending()->where('kind', TeamAccessRequest::JOIN)
                ->where('participant_id', $memberId)->lockForUpdate()->first();
            $member = $team->members()->find($memberId) ?? $join?->participant;
            if ($member === null || $member->id === $team->captain_participant_id) {
                throw ValidationException::withMessages(['newCaptain' => 'Выберите участника команды или заявителя на вступление.']);
            }

            $transfer = TeamAccessRequest::query()->create([
                'team_id' => $team->id, 'participant_id' => $member->id, 'kind' => TeamAccessRequest::TRANSFER,
                'team_name' => $team->current_name, 'name_key' => Team::nameFingerprint($team->current_name),
                'decision' => TeamAccessRequest::APPROVED, 'reviewed_by' => $staff->id,
            ]);
            $this->assignCaptain($team, $member);
            $join?->update(['decision' => TeamAccessRequest::APPROVED, 'reviewed_by' => $staff->id]);
            $this->notify($member, $team, "transfer:{$transfer->id}", "Вы назначены капитаном команды «{$team->current_name}».");
        }, attempts: 3);
    }

    private function assignCaptain(Team $team, Participant $participant): void
    {
        if ($team->captain_participant_id !== null) {
            TeamMembershipPeriod::end($team, $team->captain_participant_id);
        }
        TeamMembershipPeriod::begin($team, $participant->id);
        $team->forceFill(['captain_participant_id' => $participant->id])->save();
        $team->members()->detach($participant->id);
    }

    private function notifyDecision(TeamAccessRequest $access): void
    {
        $subject = $access->kind === TeamAccessRequest::CLAIM ? 'на капитанство' : 'на вступление';
        $decision = $access->decision === TeamAccessRequest::APPROVED ? 'одобрен' : 'отклонён';
        $body = "Ваш запрос {$subject} в команде «{$access->team_name}» {$decision}.";
        $this->notify($access->participant, $access->team, "decision:{$access->id}", $body);
    }

    private function notify(Participant $participant, ?Team $team, string $event, string $body): void
    {
        $participant->clientMessages()->firstOrCreate(['event_key' => "team-access:{$event}"], [
            'kind' => 'team_access', 'team_id' => $team?->id, 'status' => 'pending',
            'body' => $body."\n".route('play.account', ['section' => 'teams']),
            'occurred_at' => now(), 'next_attempt_at' => now(),
        ]);
    }
}
