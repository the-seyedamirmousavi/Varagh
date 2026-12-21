<?php

namespace App\Services\Catalog;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

final class StudioPriority
{
    // Snapshot of https://www.gutenberg.org/browse/scores/top#books-last30
    // 2026-12-13. Keep dispatch independent of the Gutenberg connection.
    private const TOP = [
        1342, 11, 84, 2701, 1661, 100, 345, 46, 98, 145,
        1513, 174, 1260, 2600, 2680, 64317, 1400, 205, 5200, 37106,
        2554, 2641, 1184, 1232, 44608, 43, 74, 67979, 6593, 394,
        16389, 76, 35, 1952, 55, 120, 2160, 1259, 1727, 6761,
        768, 4085, 1080, 3207, 135, 4300, 5197, 10, 2591, 158,
        28054, 514, 3296, 45, 59131, 1497, 3300, 844, 62704, 1228,
        36, 48151, 1998, 60230, 132, 2542, 16, 23, 26184, 33283,
        7370, 161, 53092, 25344, 2848, 8492, 7256, 20203, 34901, 1399,
        50883, 219, 408, 996, 105, 4363, 2852, 3600, 25717, 2000,
        244, 36034, 45612, 2814, 67423, 2148, 113, 215, 47001, 37134,
    ];

    // Keep only aggregate counts, never viewer identities. Expire old exposure daily.
    public static function shown(array $ids, bool $detail = false): void
    {
        if (!$ids) return;
        try {
            $key = 'studio:exposure:'.now()->format('Ymd');
            Cache::lock($key.':lock', 5)->block(1, static function () use ($key,$ids,$detail) {
                $scores = Cache::get($key, []);
                foreach (array_unique($ids) as $id) {
                    $scores[$id] = ($scores[$id] ?? 0) + ($detail ? 5 : 1);
                }
                if (count($scores) > 4000) {
                    arsort($scores);
                    $scores = array_slice($scores,0,4000,true);
                }
                Cache::put($key,$scores,now()->addDays(8));
            });
        } catch (\Throwable $error) {
            report($error);
        }
    }

    public static function artwork(Builder $eligible): ?object
    {
        $scores = [];
        for ($day=0; $day<7; $day++) {
            foreach (Cache::get('studio:exposure:'.now()->subDays($day)->format('Ymd'), []) as $id=>$score)
                $scores[$id] = ($scores[$id] ?? 0) + $score;
        }
        arsort($scores);
        foreach (array_chunk(array_keys($scores),400) as $ids) {
            $available = (clone $eligible)->whereIn('books.id',$ids)->pluck('books.id')->all();
            foreach (array_intersect($ids,$available) as $id) {
                $book = (clone $eligible)->where('books.id',$id)->lockForUpdate()->first();
                if ($book) return $book;
            }
        }
        return self::take($eligible,1)->first();
    }

    private static function rankedIds(): array
    {
        return Cache::remember('studio:priority:20261213', 300, static function () {
            $readers = DB::table('reading_sessions')->where('started_at', '>=', now()->subDays(90))
                ->where('pages_read', '>', 0)->groupBy('book_id')
                ->selectRaw('book_id, count(distinct user_id) as readers');
            $ranks = array_flip(self::TOP);
            return DB::table('books as b')->where('b.origin', 'CATALOG')->whereNull('b.user_publisher_id')
                ->leftJoinSub($readers, 'r', 'r.book_id', '=', 'b.id')
                ->where(fn ($q) => $q->where('b.featured', true)->orWhereNotNull('b.sort_order')
                    ->orWhereNotNull('r.readers')->orWhereIn('b.gutenberg_id', self::TOP))
                ->get(['b.id','b.featured','b.sort_order','b.gutenberg_id','r.readers'])
                ->sortBy(fn ($b) => [-(int)$b->featured, $b->sort_order ?? PHP_INT_MAX,
                    -(int)$b->readers, $ranks[$b->gutenberg_id] ?? PHP_INT_MAX, $b->id])
                ->pluck('id')->all();
        });
    }

    // The dispatcher already serializes claims. Rank IDs first, then lock only eligible winners.
    public static function take(Builder $eligible, int $limit): Collection
    {
        $selected = collect();
        foreach (array_chunk(self::rankedIds(), 400) as $ids) {
            $available = (clone $eligible)->whereIn('books.id', $ids)->pluck('books.id')->all();
            $selected = $selected->concat(array_intersect($ids, $available))->take($limit);
            if ($selected->count() === $limit) break;
        }
        if ($selected->count() < $limit) {
            $best = DB::table('book_categories as bc')->join('categories as c','c.id','=','bc.category_id')
                ->where('c.slug','like','pg-best-books-ever-listings-%')->select('bc.book_id');
            $extra = (clone $eligible)->whereNotIn('books.id', $selected)->whereIn('books.id', $best)
                ->limit($limit - $selected->count())->pluck('books.id');
            $selected = $selected->concat($extra);
        }
        if ($selected->count() < $limit) {
            $selected = $selected->concat((clone $eligible)->whereNotIn('books.id', $selected)
                ->limit($limit - $selected->count())->pluck('books.id'));
        }
        if ($selected->isEmpty()) return collect();
        $rows = (clone $eligible)->whereIn('books.id', $selected)->lockForUpdate()->get()->keyBy('id');
        return $selected->map(fn ($id) => $rows->get($id))->filter()->values();
    }
}
