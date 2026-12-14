<?php

namespace App\Services\ClientCommunications;

use App\Models\Game;
use App\Services\TeamSegmentation\RefreshTeams;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AttendanceReport
{
    /** @param list<int> $reportedIds */
    public function confirm(Game $game, array $reportedIds): void
    {
        DB::transaction(function () use ($game, $reportedIds): void {
            $game = Game::query()->lockForUpdate()->findOrFail($game->id);
            $time = now('UTC');
            $game->forceFill(['report_ready_at' => $game->report_ready_at ?? $time])->save();
            $game->participations()->whereNotIn('id', $reportedIds)->whereNotNull('report_confirmed_at')
                ->update(['report_confirmed_at' => null]);
            $game->participations()->whereIn('id', $reportedIds)
                ->whereNull('report_confirmed_at')->update(['report_confirmed_at' => $time]);

            $rows = $game->participations()->whereNotNull('report_confirmed_at')->get();
            $registrations = $game->websiteRegistrations()->whereNull('cancelled_at')->get();
            $reserved = $game->participations()->where('registration_match_manual', true)
                ->whereNotNull('website_registration_id')->pluck('website_registration_id')->all();
            $matches = [];
            foreach ($rows->where('registration_match_manual', false) as $row) {
                $byId = $registrations->where('team_id', $row->team_id);
                $candidates = $byId->isNotEmpty() ? $byId : $registrations->filter(
                    fn ($registration) => $registration->matchesReportedTeamName($row->team_name_at_time)
                );
                if ($candidates->count() === 1 && ! in_array($candidates->first()->id, $reserved, true)) {
                    $matches[$row->id] = $candidates->first()->id;
                }
            }

            $counts = array_count_values($matches);
            $changes = [];
            foreach ($game->participations()->where('registration_match_manual', false)->get() as $row) {
                $candidate = $matches[$row->id] ?? null;
                $match = $candidate !== null && $counts[$candidate] === 1 ? $candidate : null;
                if ($row->website_registration_id !== $match) {
                    $row->forceFill(['website_registration_id' => null, 'registration_matched_at' => null])->save();
                    if ($match !== null) {
                        $changes[$row->id] = $match;
                    }
                }
            }
            foreach ($changes as $rowId => $registrationId) {
                $game->participations()->whereKey($rowId)->update([
                    'website_registration_id' => $registrationId, 'registration_matched_at' => $time,
                ]);
            }
            $segments = app(RefreshTeams::class);
            $segments->afterCommit($segments->gameTeams($game));
        }, attempts: 3);
    }

    public function match(Game $game, int $rowId, ?int $registrationId): void
    {
        DB::transaction(function () use ($game, $rowId, $registrationId): void {
            $game = Game::query()->lockForUpdate()->findOrFail($game->id);
            $row = $game->participations()->whereNotNull('report_confirmed_at')->findOrFail($rowId);
            if ($registrationId !== null) {
                $game->websiteRegistrations()->whereNull('cancelled_at')->findOrFail($registrationId);
                if ($game->participations()->where('website_registration_id', $registrationId)->whereKeyNot($rowId)->exists()) {
                    throw ValidationException::withMessages(['report_match' => 'Эта заявка уже сопоставлена с другой командой отчёта.']);
                }
            }

            $row->forceFill([
                'website_registration_id' => $registrationId,
                'registration_matched_at' => $registrationId === null ? null : ($row->website_registration_id === $registrationId ? $row->registration_matched_at : now('UTC')),
                'registration_match_manual' => true,
            ])->save();
            $segments = app(RefreshTeams::class);
            $segments->afterCommit($segments->gameTeams($game));
        }, attempts: 3);
    }
}
