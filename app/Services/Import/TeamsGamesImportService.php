<?php

namespace App\Services\Import;

use App\Models\Game;
use App\Models\GameCategory;
use App\Models\GameParticipation;
use App\Models\Product;
use App\Models\Team;
use App\Models\TeamNameHistory;
use App\Services\ClientCommunications\AttendanceReport;
use Illuminate\Cache\DatabaseStore;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Throwable;

class TeamsGamesImportService
{
    public function __construct(private TeamsGamesWorkbook $workbook, private AttendanceReport $reports) {}

    /** @return list<array<string, mixed>> */
    public function preview(string $path): array
    {
        $rows = $this->workbook->read($path);
        $pairs = [];
        foreach ($rows as $index => &$row) {
            if (isset($row['status'])) {
                continue;
            }

            $column = 'Пакет, дата игры, продукт и категория';
            try {
                $game = $this->findGame($row);
                $column = 'Телефон';
                $team = $this->findTeam($row['phone']);
                $existing = $game && $team ? $game->participations()->where('team_id', $team->id)->first() : null;
                $row += $this->snapshot($game, $team, $existing);
            } catch (InvalidArgumentException $error) {
                $row = $this->rowError($row + ['column' => $column], $error->getMessage());

                continue;
            }

            $row['status'] = $existing === null ? 'new' : ($this->matches($row, $existing) ? 'matched' : 'different');
            $row['confirm_attendance'] = $game?->report_ready_at !== null && $existing?->players_count !== $row['players'];
            $gameKey = $game->id ?? serialize(array_map('mb_strtolower', [$row['product'], $row['category'], $row['game'], $row['played_at']]));
            $pairs[serialize([$gameKey, $team->id ?? $row['phone']])][] = $index;
        }
        unset($row);

        foreach ($pairs as $indexes) {
            $first = $rows[$indexes[0]];
            $conflict = collect($indexes)->contains(fn (int $index): bool => $rows[$index]['players'] !== $first['players']
                || $rows[$index]['revenue'] !== $first['revenue'] || Team::nameKey($rows[$index]['team']) !== Team::nameKey($first['team']));
            foreach ($indexes as $position => $index) {
                if ($conflict) {
                    $rows[$index] = $this->rowError($rows[$index] + ['column' => 'Команда, число игроков и выручка'], 'Несколько строк с разными результатами для одной игры и команды.');
                } elseif ($position > 0) {
                    $rows[$index]['status'] = 'matched';
                }
            }
        }

        return $rows;
    }

    /** @param list<array<string, mixed>> $rows
     * @return array<string, int>
     */
    public function summary(array $rows): array
    {
        $stats = array_fill_keys(['new', 'different', 'created', 'updated', 'matched', 'unselected', 'error'], 0);
        foreach ($rows as $row) {
            $stats[$row['status']]++;
        }

        return ['read' => count($rows)] + $stats;
    }

    /** @param list<array<string, mixed>> $rows
     * @param  array<int, mixed>  $selected
     * @param  array<int, mixed>  $confirmed
     * @return list<array<string, mixed>>
     */
    public function apply(array $rows, array $selected, array $confirmed = [], bool $console = false): array
    {
        // Existing games are locked in each transaction. This lock also serializes
        // competing imports when the game or team has not been created yet.
        /** @var DatabaseStore $store */
        $store = Cache::store('database')->getStore();

        return $store->lock('teams-games-import', 1800)->block(10, function () use ($rows, $selected, $confirmed, $console): array {
            foreach ($rows as &$row) {
                if (! in_array($row['status'], ['new', 'different'], true)) {
                    continue;
                }
                if ($console && $row['status'] === 'different') {
                    continue;
                }
                if (! ($selected[$row['row']] ?? false)) {
                    $row['status'] = 'unselected';

                    continue;
                }
                if ($row['confirm_attendance'] && ! ($confirmed[$row['row']] ?? false)) {
                    $row = $this->rowError($row, 'Отдельно подтвердите изменение явки в итоговом отчёте.');

                    continue;
                }
                try {
                    $row = DB::transaction(fn (): array => $this->applyRow($row), attempts: 3);
                } catch (Throwable $error) {
                    if (! $error instanceof InvalidArgumentException) {
                        report($error);
                    }
                    $row = $this->rowError($row, $error instanceof InvalidArgumentException
                        ? $error->getMessage() : 'Строку не удалось сохранить. Проверьте файл и повторите сверку.');
                }
            }

            return $rows;
        });
    }

    /** @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function applyRow(array $row): array
    {
        $game = $this->findGame($row, lock: true);
        $team = $this->findTeam($row['phone'], lock: true);
        $existing = $game && $team ? $game->participations()->where('team_id', $team->id)->lockForUpdate()->first() : null;
        $current = $this->snapshot($game, $team, $existing);

        if ($existing !== null && $this->matches($row, $existing)) {
            return array_replace($row, $current, ['status' => 'matched']);
        }

        if (($row['game_id'] !== null && $row['game_id'] !== $current['game_id'])
            || ($row['team_id'] !== null && $row['team_id'] !== $current['team_id'])
            || $row['before'] !== $current['before'] || $row['report'] !== $current['report']
            || $row['cancelled_at'] !== $current['cancelled_at']) {
            return $this->rowError($row + ['current' => $current], 'Данные изменились после предпросмотра. Проверьте файл заново.');
        }

        $game ??= $this->createGame($row);
        $team = $this->recordTeam($row, $team);
        $created = $existing === null;
        $existing ??= $game->participations()->make(['team_id' => $team->id, 'team_name_at_time' => $row['team']]);
        $playersChanged = $existing->players_count !== $row['players'];
        $returning = $row['players'] > 0 && $existing->players_count === 0;
        $existing->fill(['players_count' => $row['players'], 'revenue' => $row['revenue']])->save();
        $game->syncRevenueFromItems();

        if ($playersChanged && $game->report_ready_at !== null && ! $game->isUpcoming() && $game->cancelled_at === null) {
            $ids = $game->participations()->whereNotNull('report_confirmed_at')->pluck('id')->all();
            if ($returning) {
                $existing->forceFill(['report_confirmed_at' => null])->save();
            }
            $this->reports->confirm($game, array_values(array_unique([...$ids, $existing->id])));
        }

        return array_replace($row, ['status' => $created ? 'created' : 'updated', 'game_id' => $game->id]);
    }

    /** @param array<string, mixed> $row */
    private function findGame(array $row, bool $lock = false): ?Game
    {
        $games = Game::query()->where('name', $row['game'])->where('played_at', $row['played_at'])
            ->whereHas('product', fn ($query) => $query->where('name', $row['product']))
            ->whereHas('category', fn ($query) => $query->where('name', $row['category']))
            ->when($lock, fn ($query) => $query->lockForUpdate())->limit(2)->get();
        if ($games->count() > 1) {
            throw new InvalidArgumentException('В CRM несколько игр с таким названием, датой, продуктом и категорией.');
        }

        return $games->first();
    }

    private function findTeam(string $phone, bool $lock = false): ?Team
    {
        $teams = Team::query()->whereIn('phone', [$phone, '8'.substr($phone, 1)])
            ->when($lock, fn ($query) => $query->lockForUpdate())->limit(2)->get();
        if ($teams->count() > 1) {
            throw new InvalidArgumentException('Один телефон соответствует нескольким командам в CRM.');
        }

        return $teams->first();
    }

    /** @return array<string, mixed> */
    private function snapshot(?Game $game, ?Team $team, ?GameParticipation $row): array
    {
        return [
            'game_id' => $game?->id,
            'team_id' => $team?->id,
            'report' => $game?->report_ready_at?->toDateTimeString(),
            'cancelled_at' => $game?->cancelled_at?->toDateTimeString(),
            'before' => $row === null ? null : [
                'id' => $row->id,
                'players' => $row->players_count,
                'revenue' => $row->revenue,
                'reported_at' => $row->report_confirmed_at?->toDateTimeString(),
                'updated_at' => $row->updated_at?->toDateTimeString(),
            ],
        ];
    }

    /** @param array<string, mixed> $row */
    private function matches(array $row, GameParticipation $existing): bool
    {
        return $row['players'] === $existing->players_count && $row['revenue'] === $existing->revenue;
    }

    /** @param array<string, mixed> $row */
    private function createGame(array $row): Game
    {
        $product = Product::firstOrCreate(['name' => $row['product']]);
        $category = GameCategory::firstOrCreate(['product_id' => $product->id, 'name' => $row['category']]);

        return Game::create([
            'product_id' => $product->id, 'category_id' => $category->id, 'name' => $row['game'], 'played_at' => $row['played_at'],
        ]);
    }

    /** @param array<string, mixed> $row */
    private function recordTeam(array $row, ?Team $team): Team
    {
        if ($team === null) {
            $team = new Team(['phone' => $row['phone'], 'captain_name' => $row['captain'], 'email' => $row['email']]);
            $team->saveImportedName($row['team'], 'Импорт');
        } elseif ($team->current_name !== $row['team'] && $team->captain_participant_id === null
            && ($team->last_game_at === null || $row['played_at'] >= $team->last_game_at->toDateTimeString())) {
            $team->saveImportedName($row['team'], 'Импорт');
        }

        if ($team->wasRecentlyCreated || $team->current_name !== $row['team'] || $team->wasChanged('current_name')) {
            TeamNameHistory::firstOrCreate(['team_id' => $team->id, 'name' => $row['team'], 'used_at' => $row['played_at']]);
        }

        return $team;
    }

    /** @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function rowError(array $row, string $reason): array
    {
        return array_replace($row, ['status' => 'error', 'reason' => $reason]);
    }
}
