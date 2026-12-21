<?php

namespace App\Services\Catalog;

use App\Models\Book;
use App\Support\CurrentInstall;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

final class StoreFeed
{
    private const DISCOVERY = 0.30;
    private const FEATURES = ['category:' => ['book_categories','category_id',3], 'tag:' => ['book_tags','tag',1]];

    public function page(Builder $query, ?string $viewer, int $page, int $size, bool $banners = false, ?string $preferred = null, ?string $sort = null)
    {
        $key = 'feed:v4:'.hash('sha256', serialize([$viewer, CurrentInstall::id(), $preferred, $banners, $size, $sort, $query->toSql(), $query->getBindings()]));
        $previous = Cache::get($key, []);
        $ids = $previous;
        if ($page === 0 || !$ids) {
            $weights = $viewer ? $this->taste($viewer) : [];
            $ids = $this->rank($query, $weights, $size, $banners, array_slice($previous, 0, $size), $preferred);
            Cache::put($key, $ids, now()->addHours(2));
        }
        // Keep the refresh order across scroll requests. Always reapply live visibility constraints.
        $offset = $page * $size;
        $slice = array_slice($ids, $offset, $size);
        $books = (clone $query)->whereIn('books.id', $slice)->get()->keyBy('id');
        $ordered = collect($slice)->map(fn ($id) => $books->get($id))->filter()->values();
        if (!$banners && count($slice) < $size) {
            $tail = (clone $query)->whereNotIn('books.id', $ids)->offset(max(0, $offset - count($ids)))
                ->limit($size - count($slice))->get();
            return $ordered->concat($tail);
        }
        return $ordered;
    }

    private function taste(string $viewer): array
    {
        $cached = DB::table('user_banner_preferences')->where('user_id', $viewer)->first();
        if ($cached && Carbon::parse($cached->updated_at)->gt(now()->subMinutes(5))) {
            return json_decode($cached->weights, true, flags: JSON_THROW_ON_ERROR);
        }
        // LibraryService invalidates this row as soon as new reading sessions arrive.
        $reads = DB::table('reading_sessions')->where('user_id', $viewer)->where('pages_read', '>', 0)
            ->whereBetween('started_at', [now()->subDays(90), now()])->groupBy('book_id')
            ->selectRaw('book_id, SUM(pages_read) AS pages, COUNT(DISTINCT DATE(started_at)) AS days_read, MAX(started_at) AS latest')
            ->orderByDesc('latest')->limit(100)->get()->keyBy('book_id');
        $weights = [];
        foreach (self::FEATURES as $prefix => [$table, $column, $factor]) {
            foreach (DB::table($table)->whereIn('book_id', $reads->keys())->get(['book_id', $column]) as $row) {
                $read = $reads[$row->book_id];
                $age = Carbon::parse($read->latest)->diffInDays(now());
                $strength = (1 + log(1 + min(100, $read->pages)) + min(4, $read->days_read - 1)) * (0.5 ** ($age / 21));
                $key = $prefix.$row->{$column};
                $weights[$key] = ($weights[$key] ?? 0) + $factor * $strength;
            }
        }
        arsort($weights);
        $weights = array_slice($weights, 0, 40, true);
        DB::table('user_banner_preferences')->upsert([[
            'user_id' => $viewer, 'weights' => json_encode($weights, JSON_THROW_ON_ERROR), 'updated_at' => now(),
        ]], ['user_id'], ['weights', 'updated_at']);
        return $weights;
    }

    private function rank(Builder $query, array $weights, int $size, bool $banners, array $previous, ?string $preferred): array
    {
        // Bound memory even for large imported catalogues. Include matches outside the newest titles.
        $pool = (clone $query)->without('categories');
        if (!$banners) {
            $pool->select(['books.id','books.has_pdf','books.audiobook_enabled','books.audio_track_count',
                'books.edition_number','books.language','books.has_cover','books.content_version','books.sort_order','books.studio_process_signatures']);
        }
        $limit = max(100, 5 * $size);
        $books = (clone $pool)->limit($limit)->get()->keyBy('id');
        $hasMoreCandidates = $books->count() === $limit;
        if ($hasMoreCandidates) {
            $recent = (clone $pool)->whereNotNull('books.studio_process_signatures')->reorder()
                ->orderByDesc('books.updated_at')->orderBy('books.id')->limit($limit)->get();
            $books = $books->union($recent->keyBy('id'));
        }
        $top = array_slice($weights, 0, 12, true);
        $matches = function ($q) use ($top) {
            foreach (self::FEATURES as $prefix => [$table, $column]) {
                $values = [];
                foreach ($top as $key => $weight) {
                    if (str_starts_with($key, $prefix)) $values[] = substr($key, strlen($prefix));
                }
                if ($values) $q->orWhereIn('books.id', DB::table($table)->select('book_id')->whereIn($column, $values));
            }
        };
        if ($top && $hasMoreCandidates) {
            foreach ([(clone $pool)->where($matches), (clone $pool)->whereNot($matches)] as $part) {
                $books = $books->union($part->limit($limit)->get()->keyBy('id'));
            }
        }
        if ($hasMoreCandidates) {
            $sample = (clone $pool)->reorder()->whereNotIn('books.id', $books->keys())
                ->whereNotIn('books.id', $previous)->inRandomOrder()->limit($limit)->get();
            $books = $books->union($sample->keyBy('id'));
        }
        $posterBooks = DB::table('book_posters')->whereIn('book_id', $books->keys())
            ->distinct()->pluck('book_id')->flip();
        $scores = $classified = [];
        foreach (self::FEATURES as $prefix => [$table, $column]) {
            if (!$top) break;
            $features = DB::table($table)->whereIn('book_id', $books->keys())->get(['book_id', $column]);
            $frequency = $features->countBy($column);
            foreach ($features as $row) {
                $classified[$row->book_id] = true;
                $value = $top[$prefix.$row->{$column}] ?? 0;
                // A shared catch-all category cannot distinguish a reader's interests.
                if ($books->count() > 1 && $frequency[$row->{$column}] === $books->count()) continue;
                $scores[$row->book_id] = ($scores[$row->book_id] ?? 0) + $value;
            }
        }
        $editions = $preferred ? DB::table('book_editions')->whereIn('book_id', $books->keys())
            ->where('language', $preferred)->whereNotNull('storage_key')->pluck('book_id')->flip() : collect();
        // «جلد آماده» اولین اولویت فروشگاه است: کتاب‌های با جلد جلوتر نمایش داده می‌شوند.
        $campaigns = $related = $other = $ready = $cover = [];
        foreach ($books as $id => $book) {
            if ($banners && $book->featured && !$campaigns) {
                $campaigns[] = $id;
                continue;
            }
            $score = $scores[$id] ?? 0;
            $cover[$id] = (int) $book->has_cover;
            $ready[$id] = (int) ($book->has_pdf || ($book->audiobook_enabled && $book->audio_track_count > 0));
            $languageMatch = $preferred && ($book->language === $preferred || isset($editions[$id]));
            $coverRank = $cover[$id] * 2 + (int) isset($posterBooks[$id]);
            $rank = [$cover[$id], $ready[$id], $languageMatch, $coverRank, isset($classified[$id]), $this->quality($book) + log(1 + $score)
                + ($book->sort_order !== null ? 1 : 0)
                + ($top ? .15 : 3) * log(1 + (int) $book->banner_readers) + random_int(0, 999) / 1000
                - (in_array($id, $previous, true) ? 1 : 0)];
            if ($score > 0) $related[$id] = $rank;
            else $other[$id] = [$cover[$id], $ready[$id], !in_array($id, $previous, true), ...array_slice($rank, 2)];
        }
        arsort($related);
        arsort($other);
        $a = array_keys($related);
        $b = array_keys($other);
        // A book outranks another when its cover/readiness pair is stronger; discovery only fills in ties.
        $better = function (string $x, string $y, int $discovers) use ($cover, $ready): bool {
            if ($cover[$x] !== $cover[$y]) return $cover[$x] > $cover[$y];
            if ($ready[$x] !== $ready[$y]) return $ready[$x] > $ready[$y];

            return $discovers === 1;
        };
        $ids = $campaigns;
        $count = $books->count();
        $i = $j = $discovered = 0;
        while (count($ids) < $count) {
            $position = count($ids) % $size + 1;
            if ($position === 1) $discovered = 0;
            $discover = count($ids) > count($campaigns) && round($position * self::DISCOVERY) > $discovered;
            if (!isset($a[$i]) || (isset($b[$j]) && $better($b[$j], $a[$i], $discover ? 1 : 0))) {
                $ids[] = $b[$j++];
                $discovered++;
            } else {
                $ids[] = $a[$i++];
            }
        }
        // Even a small shelf with strongly separated scores should change on refresh.
        if ($previous === array_slice($ids, 0, $size)) {
            foreach ([$a, $b] as $group) {
                if (count($group) < 2) continue;
                $first = array_search($group[0], $ids, true);
                $second = array_search($group[1], $ids, true);
                if ($first < $size && $cover[$group[0]] === $cover[$group[1]] && $ready[$group[0]] === $ready[$group[1]]) {
                    [$ids[$first], $ids[$second]] = [$ids[$second], $ids[$first]];
                    break;
                }
            }
        }
        return $ids;
    }

    private function quality(Book $book): float
    {
        $latest = $version = 0;
        $stages = [];
        foreach ($book->studio_process_signatures ?? [] as $receipt) {
            if (empty($receipt['signature']) || empty($receipt['stage'])) continue;
            $stages[$receipt['stage']] = true;
            if (isset($receipt['version'])) $version = max($version, (int)$receipt['version']);
            elseif (preg_match('/-v(\d+)$/', $receipt['algorithm'] ?? '', $m)) $version = max($version, (int) $m[1]);
            $latest = max($latest, (int) strtotime($receipt['recordedAt'] ?? ''));
        }
        $freshness = $latest ? 1 / (1 + max(0, now()->timestamp - $latest) / (30 * 86400)) : 0;
        return log(1 + count($stages)) + log(1 + $version) + $freshness
            + .35 * min(4, (int) $book->edition_number) + .4 * (int) $book->has_cover;
    }
}
