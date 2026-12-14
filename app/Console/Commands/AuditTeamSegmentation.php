<?php

namespace App\Console\Commands;

use App\Models\Game;
use App\Models\Team;
use App\Models\TeamSegmentationRule;
use App\Services\TeamSegmentation\Profiles;
use Illuminate\Console\Command;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Console\Output\OutputInterface;

class AuditTeamSegmentation extends Command
{
    protected $signature = 'teams:audit-segmentation
        {--candidates : Вывести CSV строк, для которых нужно проверить источник}
        {--verify= : Файл с проверенными ID участий, по одному на строку}';

    protected $description = 'Сверяет исторические участия и сравнивает текущие и рассчитанные профили команд';

    public function handle(Profiles $profiles): int
    {
        $now = now();
        $path = $this->option('verify');
        if ($path !== null && ! $this->verifyRows($profiles, $path, Game::latestCompletedStart($now))) {
            return self::FAILURE;
        }

        if ($this->option('candidates')) {
            $this->csv(['participation_id', 'team_id', 'game_id', 'played_at', 'players_count', 'ruda_event_day_id']);
            foreach ($this->candidates(Game::latestCompletedStart($now))
                ->select('p.id', 'p.team_id', 'p.game_id', 'g.played_at', 'p.players_count', 'g.ruda_event_day_id')->lazyById(200, 'p.id', 'id') as $row) {
                $this->csv((array) $row);
            }

            return self::SUCCESS;
        }

        $this->csv([
            'team_id', 'archived', 'games_before', 'games_after', 'last_game_before', 'last_game_after',
            'stage_before', 'stage_after', 'activity_before', 'activity_after',
        ]);
        DB::transaction(fn () => $profiles->eachProfile(
            Team::query(),
            TeamSegmentationRule::current(),
            $now,
            fn (Team $team, array $new) => $this->csv([
                $team->id, $team->archived_at === null ? 0 : 1,
                $team->games_count, $new['games_count'],
                $team->last_game_at?->toDateTimeString(), $new['last_game_at'],
                $team->lifecycle_stage, $new['lifecycle_stage'], $team->activity_status, $new['activity_status'],
            ]),
        ));

        return self::SUCCESS;
    }

    private function candidates(string $completedThrough): Builder
    {
        return DB::table('game_participations as p')->join('games as g', 'g.id', '=', 'p.game_id')
            ->whereNull('g.cancelled_at')->whereNull('g.deleted_at')->whereNull('g.report_ready_at')
            ->where('g.played_at', '<=', $completedThrough)
            ->where('p.players_count', '>', 0)->whereNull('p.report_confirmed_at')
            ->where('p.legacy_attendance_verified', false);
    }

    private function verifyRows(Profiles $profiles, string $path, string $completedThrough): bool
    {
        if (! is_file($path) || ! is_readable($path)) {
            $this->error('Файл с ID участий недоступен.');

            return false;
        }

        $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        $ids = array_unique(array_map(fn ($line) => filter_var(trim($line), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]), $lines ?: []), SORT_REGULAR);
        if ($ids === [] || in_array(false, $ids, true)) {
            $this->error('Нужны положительные целые ID участий, по одному на строку.');

            return false;
        }

        return $profiles->withRules(function (TeamSegmentationRule $rules) use ($profiles, $ids, $completedThrough) {
            $eligible = [];
            $teams = [];
            foreach (array_chunk($ids, 200) as $batch) {
                $rows = $this->candidates($completedThrough)->whereIntegerInRaw('p.id', $batch)->get(['p.id', 'p.team_id']);
                $eligible = [...$eligible, ...$rows->pluck('id')->all()];
                $teams = [...$teams, ...$rows->pluck('team_id')->all()];
                $eligible = [...$eligible, ...DB::table('game_participations')->whereIntegerInRaw('id', $batch)
                    ->where('legacy_attendance_verified', true)->pluck('id')->all()];
            }
            $invalid = array_diff($ids, $eligible);
            if ($invalid !== []) {
                $this->error('Эти строки не подходят для исторического подтверждения — '.implode(', ', $invalid));

                return false;
            }
            foreach (array_chunk($ids, 200) as $batch) {
                DB::table('game_participations')->whereIntegerInRaw('id', $batch)->update(['legacy_attendance_verified' => true]);
            }
            if ($rules->version > 0 && $teams !== []) {
                $profiles->persist(Team::query()->whereIntegerInRaw('id', array_unique($teams)), $rules, now());
            }

            return true;
        });
    }

    private function csv(array $cells): void
    {
        $this->output->writeln(implode(',', array_map(
            fn ($cell) => '"'.str_replace('"', '""', (string) $cell).'"',
            $cells,
        )), OutputInterface::OUTPUT_RAW);
    }
}
