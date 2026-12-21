<?php

namespace App\Services\Catalog;

use App\Support\Sql;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/** A single, lexicographic store order, applied before LIMIT/OFFSET. */
final class StoreRanking
{
    private const FEATURES = [
        'category:' => ['book_categories', 'category_id'],
        'tag:' => ['book_tags', 'tag'],
    ];

    public static function order(Builder $builder, ?string $sort = null, array $weights = []): Builder
    {
        $builder->reorder();
        if ($sort === 'TITLE') {
            return $builder->orderBy('books.title')->orderBy('books.id');
        }

        // The same cover rule used by CatalogService::withOwnership(): an available
        // edition cover is a visible cover even if books.has_cover is false.
        $builder->orderByRaw('CASE WHEN books.has_cover = ? OR EXISTS (
            SELECT 1 FROM book_editions AS ranked_cover
            WHERE ranked_cover.book_id = books.id
              AND ranked_cover.storage_key IS NOT NULL
              AND ranked_cover.cover_sha256 IS NOT NULL
        ) THEN 0 ELSE 1 END', [true]);

        $builder->orderByRaw('CASE WHEN '.self::persianTitleCondition().' THEN 0 ELSE 1 END');

        // Taste is never allowed to outrank either of the two hard priorities.
        // Aggregate only matching category/tag rows, with at most one row per book
        // in each join, so pagination cannot produce duplicates.
        $score = self::joinTaste($builder, $weights);
        if ($score !== []) {
            $builder->orderByRaw('('.implode(' + ', $score).') DESC');
        }

        // Deterministic tie-breaks. Manual position is meaningful only inside a tie.
        $builder->orderByRaw('CASE WHEN books.sort_order IS NULL THEN 1 ELSE 0 END')
            ->orderBy('books.sort_order');
        if ($sort === 'EDITION_DESC') {
            $builder->orderByDesc('books.edition_number');
        }
        return $builder->orderByDesc('books.published_at')->orderBy('books.id');
    }

    private static function persianTitleCondition(): string
    {
        // Follow Book::localizedTitles(): the original title wins for its language,
        // and a missing original language is treated as fa by that model.
        $driver = DB::getDriverName();
        $original = self::nonBlank('books.title', $driver);
        if (Sql::mysql()) {
            $json = "CASE WHEN JSON_VALID(books.titles) THEN books.titles ELSE '{}' END";
            $value = "JSON_EXTRACT(($json), '$.fa')";
            $translated = "JSON_TYPE($value) = 'STRING' AND ".self::nonBlank("JSON_UNQUOTE($value)", $driver);
        } elseif ($driver === 'pgsql') {
            $translated = "jsonb_typeof(books.titles::jsonb -> 'fa') = 'string' AND "
                .self::nonBlank("(books.titles::jsonb ->> 'fa')", $driver);
        } else {
            $json = "CASE WHEN json_valid(books.titles) THEN books.titles ELSE '{}' END";
            $translated = "json_type(($json), '$.fa') = 'text' AND "
                .self::nonBlank("json_extract(($json), '$.fa')", $driver);
        }
        $isOriginalFa = "COALESCE(NULLIF(books.language, ''), 'fa') = 'fa'";
        return "(($isOriginalFa AND $original) OR (NOT ($isOriginalFa) AND ($translated)))";
    }

    private static function nonBlank(string $expression, string $driver): string
    {
        $char = $driver === 'pgsql' ? 'chr' : 'char';
        foreach ([9, 10, 13] as $code) {
            $expression = "replace($expression, $char($code), '')";
        }
        return "length(trim(coalesce($expression, ''))) > 0";
    }

    private static function joinTaste(Builder $builder, array $weights): array
    {
        // Same top-12 feature budget as the previous feed. Values are bound, not SQL.
        $weights = array_filter($weights, fn ($v) => is_numeric($v) && is_finite((float) $v) && (float) $v > 0);
        arsort($weights, SORT_NUMERIC);
        $weights = array_slice($weights, 0, 12, true);
        $scores = [];
        foreach (self::FEATURES as $prefix => [$table, $column]) {
            $values = $bindings = $cases = [];
            foreach ($weights as $key => $weight) {
                if (!str_starts_with((string) $key, $prefix)) continue;
                $value = substr((string) $key, strlen($prefix));
                if ($value === '') continue;
                $values[] = $value;
                $bindings[] = $value;
                $bindings[] = (float) $weight;
                $cases[] = "WHEN $column = ? THEN ?";
            }
            if ($values === []) continue;
            $alias = 'store_taste_'.count($scores);
            $matching = DB::table($table)->whereIn($column, $values)->groupBy('book_id')
                ->selectRaw('book_id, SUM(CASE '.implode(' ', $cases).' ELSE 0.0 END) AS taste_score', $bindings);
            $builder->leftJoinSub($matching, $alias, "$alias.book_id", '=', 'books.id');
            $scores[] = "COALESCE($alias.taste_score, 0)";
        }
        if ($scores !== []) {
            // Avoid exposing joined columns or overwriting Book attributes.
            $builder->select('books.*');
        }
        return $scores;
    }
}
