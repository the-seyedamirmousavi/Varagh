<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * The few places where raw SQL differs between PostgreSQL, MySQL/MariaDB and SQLite (the three databases the
 * server runs on). Everything else goes through Eloquent / the query builder.
 */
final class Sql
{
    public static function mysql(): bool
    {
        return in_array(DB::getDriverName(), ['mysql', 'mariadb'], true);
    }

    /** Creates a unique index that only constrains rows matching [$where] (PostgreSQL/SQLite: partial index). */
    public static function uniqueWhere(string $table, string $name, array $columns, string $where): void
    {
        $cols = implode(', ', $columns);
        if (! self::mysql()) {
            DB::statement("create unique index {$name} on {$table} ({$cols}) where {$where}");

            return;
        }
        // MySQL has no partial indexes: a generated column that is NULL for the other rows does the same job,
        // because NULLs never collide in a unique index.
        $key = $name.'_k';
        DB::statement("alter table {$table} add column {$key} tinyint generated always as (case when {$where} then 1 else null end) virtual");
        DB::statement("create unique index {$name} on {$table} ({$cols}, {$key})");
    }

    /** `ESCAPE` clause for LIKE patterns written with a backslash as the escape character (see Util::escapeLike). */
    public static function likeEscape(): string
    {
        return self::mysql() ? "escape '\\\\'" : "escape '\\'";
    }

    /** A column as text, for LIKE on uuid columns. */
    public static function text(string $column): string
    {
        return self::mysql() ? "cast({$column} as char)" : "cast({$column} as text)";
    }

    /** 'YYYY-MM-DD' of a datetime column. */
    public static function day(string $column): string
    {
        return match (DB::getDriverName()) {
            'sqlite' => "strftime('%Y-%m-%d', {$column})",
            'mysql', 'mariadb' => "date_format({$column}, '%Y-%m-%d')",
            default => "to_char({$column}, 'YYYY-MM-DD')",
        };
    }
}
