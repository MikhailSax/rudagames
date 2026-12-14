<?php

namespace App\Services\TeamSegmentation;

use App\Models\Team;
use App\Models\TeamSegmentationRule;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class Profiles
{
    public const STAGES = ['новая', 'развивающаяся', 'постоянная', 'ядро сообщества'];

    public const STATUSES = ['активная', 'остывающая', 'спящая', 'потерянная'];

    public function __construct(private Attendance $attendance) {}

    public function preview(TeamSegmentationRule $proposed, int $expectedVersion): array
    {
        return DB::transaction(function () use ($proposed, $expectedVersion) {
            $current = TeamSegmentationRule::current();
            $this->checkVersion($current, $expectedVersion);
            $counts = [
                'lifecycle_stage' => array_fill_keys([...self::STAGES, ''], 0),
                'activity_status' => array_fill_keys([...self::STATUSES, ''], 0),
            ];
            $result = ['before' => $counts, 'after' => $counts, 'changed' => 0];

            $this->eachProfile(Team::query()->active(), $proposed, now(), function (Team $team, array $profile) use (&$result) {
                foreach (['lifecycle_stage', 'activity_status'] as $field) {
                    $saved = $team->$field ?? '';
                    $bucket = isset($result['before'][$field][$saved]) ? $saved : '';
                    $result['before'][$field][$bucket]++;
                    $result['after'][$field][$profile[$field] ?? '']++;
                }

                if ($this->segmentChanged($team, $profile)) {
                    $result['changed']++;
                }
            });

            return $result;
        });
    }

    public function apply(TeamSegmentationRule $proposed, int $expectedVersion, int $staffId): array
    {
        return $this->withRules(function (TeamSegmentationRule $current) use ($proposed, $expectedVersion, $staffId) {
            $this->checkVersion($current, $expectedVersion);
            $now = now();
            $changed = $this->persist(Team::query(), $proposed, $now);
            $current->fill($proposed->thresholds())->forceFill([
                'version' => $current->version + 1,
                'changed_by' => $staffId,
                'changed_at' => $now,
            ])->save();

            return ['changed' => $changed, 'rules' => $current];
        });
    }

    public function withRules(Closure $operation): mixed
    {
        return DB::transaction(function () use ($operation) {
            // SQLite ignores FOR UPDATE, so acquire its write lock before reading the current version.
            if (DB::connection()->getDriverName() === 'sqlite') {
                DB::table('team_segmentation_rules')->where('id', 1)->update(['id' => 1]);
            }

            return $operation(TeamSegmentationRule::query()->lockForUpdate()->findOrFail(1));
        }, attempts: 3);
    }

    public function persist(Builder $teams, TeamSegmentationRule $rules, CarbonInterface $now): int
    {
        $changed = 0;
        $this->eachProfile($teams, $rules, $now, function (Team $team, array $profile) use (&$changed) {
            if ($this->segmentChanged($team, $profile)) {
                $changed++;
            }
            $team->fill($profile);
            if ($team->isDirty()) {
                $team->save();
            }
        });

        return $changed;
    }

    public function eachProfile(Builder $teams, TeamSegmentationRule $rules, CarbonInterface $now, Closure $visit): void
    {
        $teams->chunkById(Attendance::TEAM_BATCH_SIZE, function ($batch) use ($rules, $now, $visit) {
            $ids = $batch->modelKeys();
            $history = $this->attendance->history($ids, $now);
            $upcoming = $this->attendance->upcoming($ids, $now);

            foreach ($batch as $team) {
                $games = $history->get($team->id);
                $last = $games?->last()->played_at;
                $count = $games?->count() ?? 0;

                $visit($team, [
                    'games_count' => $count,
                    'first_game_at' => $games?->first()->played_at,
                    'last_game_at' => $last,
                    'lifecycle_stage' => match (true) {
                        $count >= $rules->core_games => self::STAGES[3],
                        $count >= $rules->regular_games => self::STAGES[2],
                        $count >= $rules->developing_games => self::STAGES[1],
                        default => self::STAGES[0],
                    },
                    'activity_status' => $upcoming->has($team->id)
                        ? self::STATUSES[0]
                        : $this->activityStatus($last, $rules, $now),
                ]);
            }
        });
    }

    private function activityStatus(?string $last, TeamSegmentationRule $rules, CarbonInterface $now): ?string
    {
        if ($last === null) {
            return null;
        }

        $start = Attendance::utcStart($last);

        return match (true) {
            Attendance::elapsedBeyond($start, $now, $rules->lost_days) => self::STATUSES[3],
            Attendance::elapsedBeyond($start, $now, $rules->dormant_days) => self::STATUSES[2],
            Attendance::elapsedBeyond($start, $now, $rules->cooling_days) => self::STATUSES[1],
            default => self::STATUSES[0],
        };
    }

    private function segmentChanged(Team $team, array $profile): bool
    {
        return $team->lifecycle_stage !== $profile['lifecycle_stage'] || $team->activity_status !== $profile['activity_status'];
    }

    private function checkVersion(TeamSegmentationRule $current, int $expectedVersion): void
    {
        if ($current->version !== $expectedVersion) {
            throw ValidationException::withMessages([
                'version' => 'Другой сотрудник изменил правила. Нажмите «Отменить», чтобы загрузить сохранённые значения.',
            ]);
        }
    }
}
