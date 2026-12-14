<?php

declare(strict_types=1);

function check(bool $valid, string $reason): void
{
    if (! $valid) {
        throw new RuntimeException($reason);
    }
}

function openDb(string $path): PDO
{
    check(is_file($path), 'Database file missing');
    $db = new PDO('sqlite:'.$path, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $db->exec('PRAGMA query_only=ON');

    return $db;
}

function ident(string $name): string
{
    return '"'.str_replace('"', '""', $name).'"';
}

function contents(PDO $db, string $table, array $columns, string $filter): array
{
    $fields = implode(', ', array_map(ident(...), $columns));
    $order = implode(', ', range(1, count($columns)));
    $rows = $db->query("SELECT $fields FROM ".ident($table)." $filter ORDER BY $order");
    $hash = hash_init('sha256');
    $count = 0;
    while (($row = $rows->fetch(PDO::FETCH_NUM)) !== false) {
        hash_update($hash, serialize($row));
        $count++;
    }

    return [$count, hash_final($hash)];
}

check(count($argv) === 4 && is_readable($argv[3]), 'Expected source, destination and migration list');
$old = openDb($argv[1]);
$new = openDb($argv[2]);
foreach ([$old, $new] as $db) {
    check($db->query('PRAGMA integrity_check')->fetchAll(PDO::FETCH_COLUMN) === ['ok'], 'Integrity check failed');
    check($db->query('PRAGMA foreign_key_check')->fetch() === false, 'Foreign key check failed');
}

$tables = $old->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name")->fetchAll(PDO::FETCH_COLUMN);
foreach ($tables as $table) {
    $columns = array_column($old->query('PRAGMA table_info('.ident($table).')')->fetchAll(PDO::FETCH_ASSOC), 'name');
    $filter = $table === 'migrations' ? 'WHERE id <= '.(int) $old->query('SELECT max(id) FROM migrations')->fetchColumn() : '';
    [$count, $hash] = contents($old, $table, $columns, $filter);
    check(contents($new, $table, $columns, $filter) === [$count, $hash], "Historical data mismatch in $table");
    if (in_array($table, ['games', 'teams', 'game_participations', 'participants', 'game_registrations', 'client_messages'], true)) {
        printf("%s %d\n", $table, $count);
    }
}
$expected = array_values(array_filter(array_map('trim', file($argv[3], FILE_IGNORE_NEW_LINES)), fn ($line) => $line !== ''));
$previous = $old->query('SELECT migration FROM migrations ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
$actual = $new->query('SELECT migration FROM migrations ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
check($actual === [...$previous, ...$expected], 'Unexpected migration list');
printf("DATA_PRESERVED tables=%d migrations=%d\n", count($tables), count($expected));
