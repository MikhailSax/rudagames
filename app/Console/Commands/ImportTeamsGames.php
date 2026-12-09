<?php

namespace App\Console\Commands;

use App\Services\Import\TeamsGamesImportService;
use Illuminate\Console\Command;
use Illuminate\Contracts\Cache\LockTimeoutException;
use InvalidArgumentException;

class ImportTeamsGames extends Command
{
    protected $signature = 'import:teams-games {file : Путь к xlsx-файлу выгрузки}';

    protected $description = 'Импорт команд, игр и участий из xlsx-выгрузки rudagames.com';

    public function handle(TeamsGamesImportService $importer): int
    {
        $path = $this->argument('file');

        if (! file_exists($path)) {
            $this->error("Файл не найден: {$path}");

            return self::FAILURE;
        }

        try {
            $rows = $importer->preview($path);
            $selected = array_fill_keys(array_column(array_filter($rows, fn (array $row): bool => $row['status'] === 'new'
                && ! $row['confirm_attendance']), 'row'), true);
            $rows = $importer->apply($rows, $selected, console: true);
        } catch (InvalidArgumentException|LockTimeoutException $error) {
            $this->error($error instanceof LockTimeoutException ? 'Сейчас выполняется другой импорт.' : $error->getMessage());

            return self::FAILURE;
        }

        $stats = $importer->summary($rows);
        $this->table(['Прочитано', 'Создано', 'Совпало', 'Расхождения', 'Требуют подтверждения', 'Ошибки'], [[
            $stats['read'], $stats['created'], $stats['matched'], $stats['different'], $stats['unselected'], $stats['error'],
        ]]);
        $problems = [];
        foreach ($rows as $row) {
            $reason = match ($row['status']) {
                'different' => "{$row['before']['players']} → {$row['players']} игроков, {$row['before']['revenue']} → {$row['revenue']} ₽. Подтвердите изменения через «Обмен данными».",
                'unselected' => 'Подтвердите изменение явки через «Обмен данными».',
                'error' => $row['reason'],
                default => null,
            };
            if ($reason !== null) {
                $problems[] = [$row['row'], $row['game'], $row['played_at'] ?? '', $row['team'], $row['column'] ?? '', $row['value'] ?? '', $reason];
            }
        }
        if ($problems !== []) {
            $this->table(['Строка', 'Игра', 'Дата', 'Команда', 'Колонка', 'Значение', 'Причина'], $problems);
        }

        return $stats['error'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
