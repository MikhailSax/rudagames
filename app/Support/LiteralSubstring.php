<?php

namespace App\Support;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Builder;

class LiteralSubstring
{
    /** @return Closure(Builder, string): Builder */
    public static function matching(Connection $connection, string $text): Closure
    {
        $driver = $connection->getDriverName();
        if ($driver === 'sqlite') {
            // SQLite's built-in LOWER only handles ASCII.
            $connection->getReadPdo()->sqliteCreateFunction(
                'mb_lower',
                static fn (?string $value): ?string => $value === null ? null : mb_strtolower($value),
                1,
            );
        }

        $pattern = '%'.strtr(mb_strtolower($text), ['!' => '!!', '%' => '!%', '_' => '!_']).'%';

        return static fn (Builder $query, string $column) => $query->whereRaw(
            match ($driver) {
                'sqlite' => "mb_lower($column) LIKE ? ESCAPE '!'",
                // Compare exact characters after lowercasing, even with an accent-insensitive collation.
                'mysql', 'mariadb' => "CAST(LOWER($column) AS BINARY) LIKE ? ESCAPE '!'",
                default => "LOWER($column) LIKE ? ESCAPE '!'",
            },
            [$pattern],
        );
    }
}
