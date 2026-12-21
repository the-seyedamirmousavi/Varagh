<?php
namespace App\Services\Catalog;

use App\Support\Sql;
use App\Support\Util;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

// Compatibility release for the installed catalogue. Keep the existing feed and access rules.
final class LocalizedSearchCatalog extends CatalogService
{
    public function storeVisible(Builder $builder): Builder
    {
        return parent::storeVisible($builder)->whereNotIn('books.id', StoreDuplicates::hidden());
    }
    public function textMatches(Builder $builder, ?string $query): Builder
    {
        if ($query === null || trim($query) === '') {
            return $builder;
        }
        $like = '%'.Util::escapeLike(mb_strtolower(trim($query))).'%';

        return $builder->where(function (Builder $w) use ($like) {
            $w->whereRaw("lower(title) like ? ".Sql::likeEscape(), [$like])
                ->orWhereRaw("lower(coalesce(author, '')) like ? ".Sql::likeEscape(), [$like]);
            // Search decoded translations, including Persian stored as JSON Unicode escapes.
            if (Sql::mysql()) {
                $w->orWhereRaw("JSON_SEARCH(LOWER(books.titles), 'one', ?) IS NOT NULL", [$like]);
            } else {
                $values = DB::getDriverName() === 'pgsql'
                    ? "jsonb_each_text(CASE WHEN jsonb_typeof(books.titles::jsonb)='object' THEN books.titles::jsonb ELSE '{}'::jsonb END)"
                    : 'json_each(books.titles)';
                $w->orWhereRaw("EXISTS (SELECT 1 FROM $values AS translation WHERE lower(translation.value) LIKE ? ".Sql::likeEscape().")", [$like]);
            }
        });
    }

}

