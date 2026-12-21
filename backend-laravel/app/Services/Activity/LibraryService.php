<?php

namespace App\Services\Activity;

use App\Models\Book;
use App\Models\FeedEvent;
use App\Models\LibraryEntry;
use App\Models\ReadingSession;
use App\Services\Catalog\BookPresenter;
use App\Support\ApiException;
use App\Support\Util;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The reader's synced library. Entries reference shared books; books submitted by readers are stored as
 * COMMUNITY metadata, matched by normalised title and author. Owning a library entry says nothing about
 * owning the book's content: that is the entitlement.
 */
class LibraryService
{
    public const STATUSES = ['WANT_TO_READ', 'READING', 'FINISHED', 'ABANDONED'];

    public function __construct(private readonly BookPresenter $presenter)
    {
    }

    public function list(string $userId): array
    {
        $rows = LibraryEntry::where('user_id', $userId)->orderByDesc('updated_at')->get();
        $books = Book::with('categories')->whereIn('id', $rows->pluck('book_id'))->get()->keyBy('id');

        $requests = !\Illuminate\Support\Facades\Schema::hasTable('book_preparation_requests') ? collect()
            : DB::table('book_preparation_requests as r')->join('library_entries as e', 'e.id', '=', 'r.entry_id')
            ->leftJoin('studio_book_work as w', 'w.book_id', '=', 'e.book_id')->where('e.user_id', $userId)
            ->get(['r.entry_id','r.language','r.target_edition','r.completed_at','w.preparation_language','w.preparation_stage','w.lease_until','w.target_edition as leased_edition'])
            ->groupBy('entry_id');
        return $rows->map(function (LibraryEntry $entry) use ($books, $requests) {
            $book = $books[$entry->book_id];
            $items = $requests->get($entry->id, collect())->map(function ($r) use ($book) {
                $active = $r->preparation_language === $r->language && $r->leased_edition === $r->target_edition
                    && $r->lease_until && now()->lt($r->lease_until);
                return ['language' => $r->language, 'targetEdition' => (int) $r->target_edition,
                    'originalLanguage' => $r->language === $book->language,
                    'status' => $r->completed_at ? 'READY' : ($active ? ($r->preparation_stage ?? 'ASSIGNED') : 'REQUESTED')];
            })->values();
            return $this->dto($entry, $book) + ['preparations' => $items];
        })->all();
    }

    /** Idempotent: a book already on the shelf returns the existing entry unchanged. */
    public function add(string $userId, array $bookMeta, string $status, ?int $rating): array
    {
        return DB::transaction(function () use ($userId, $bookMeta, $status, $rating) {
            $book = $this->matchOrCreate($bookMeta);
            $existing = LibraryEntry::where('user_id', $userId)->where('book_id', $book->id)->first();
            if ($existing !== null) {
                return $this->dto($existing, $book);
            }
            $entry = LibraryEntry::create(['user_id' => $userId, 'book_id' => $book->id, 'status' => $status, 'rating' => $rating]);
            $this->recordTransition($entry, null);

            return $this->dto($entry, $book);
        });
    }

    /** Applies only the fields present in [$patch]; bumps updatedAt. */
    public function patch(string $userId, string $entryId, mixed $patch): array
    {
        if (! is_array($patch) || ($patch !== [] && array_is_list($patch))) {
            throw ApiException::badRequest('BAD_REQUEST', 'Expected a JSON object');
        }
        $entry = (Str::isUuid($entryId) ? LibraryEntry::where('id', $entryId)->where('user_id', $userId)->first() : null)
            ?? throw ApiException::notFound('LIBRARY_ENTRY_NOT_FOUND', 'Library entry not found');
        $before = $entry->status;
        if (isset($patch['status'])) {
            if (! is_string($patch['status']) || ! in_array($patch['status'], self::STATUSES, true)) {
                throw ApiException::invalid('INVALID_STATUS', 'Unknown reading status');
            }
            $entry->status = $patch['status'];
        }
        if (array_key_exists('rating', $patch)) {
            $r = $patch['rating'];
            if ($r === null) {
                $entry->rating = null;
            } elseif (is_int($r) && $r >= 0 && $r <= 5) {
                $entry->rating = $r;
            } else {
                throw ApiException::invalid('INVALID_RATING', 'rating must be 0..5');
            }
        }
        if (isset($patch['progressPercent']) && (is_int($patch['progressPercent']) || is_float($patch['progressPercent']))) {
            $p = (float) $patch['progressPercent'];
            if ($p < 0 || $p > 1) {
                throw ApiException::invalid('INVALID_PROGRESS', 'progressPercent must be between 0 and 1');
            }
            $entry->progress_percent = $p;
        }
        if (isset($patch['currentPage']) && is_int($patch['currentPage'])) {
            if ($patch['currentPage'] < 0) {
                throw ApiException::invalid('INVALID_PAGE', 'currentPage must be zero or more');
            }
            $entry->current_page = $patch['currentPage'];
        }
        $entry->updated_at = Carbon::now();
        $entry->save();
        if ($before !== $entry->status) {
            $this->recordTransition($entry, $before);
        }

        return $this->dto($entry, Book::with('categories')->findOrFail($entry->book_id));
    }

    public function delete(string $userId, string $entryId): void
    {
        $entry = (Str::isUuid($entryId) ? LibraryEntry::where('id', $entryId)->where('user_id', $userId)->first() : null)
            ?? throw ApiException::notFound('LIBRARY_ENTRY_NOT_FOUND', 'Library entry not found');
        DB::transaction(function () use ($entry) {
            Book::whereKey($entry->book_id)->lockForUpdate()->firstOrFail();
            if (DB::table('book_preparation_requests')->where('entry_id', $entry->id)->whereNull('completed_at')->exists()) {
                throw ApiException::conflict('PREPARATION_IN_PROGRESS', 'The book is still being prepared');
            }
            $entry->delete();
        }, 3);
    }

    /** Batch upload, idempotent on (user, book, startedAt). @param list<array{bookId: string, startedAt: int, endedAt: int, pagesRead: int}> $batch */
    public function uploadSessions(string $userId, array $batch): void
    {
        if (count($batch) > 500) {
            throw ApiException::invalid('TOO_MANY_SESSIONS', 'At most 500 sessions per request');
        }
        $now = Carbon::now();
        $fresh = [];
        DB::transaction(function () use ($batch, $userId, $now, &$fresh) {
            foreach ($batch as $s) {
                $start = Carbon::createFromTimestampMsUTC($s['startedAt']);
                $end = Carbon::createFromTimestampMsUTC($s['endedAt']);
                if ($end->isBefore($start) || $start->diffInHours($end) > 24 || $start->isAfter($now->copy()->addDay())) {
                    throw ApiException::invalid('INVALID_SESSION', 'Session times are invalid');
                }
                if (! Book::whereKey($s['bookId'])->exists()) {
                    throw ApiException::notFound('BOOK_NOT_FOUND', 'Book not found: '.$s['bookId']);
                }
                $added = DB::table('reading_sessions')->insertOrIgnore([
                    'id' => (string) Str::uuid(), 'user_id' => $userId, 'book_id' => $s['bookId'],
                    'started_at' => $start->format('Y-m-d H:i:s.u'), 'ended_at' => $end->format('Y-m-d H:i:s.u'),
                    'pages_read' => $s['pagesRead'],
                ]);
                if ($added > 0) {
                    $fresh[] = [
                        'ref' => $s['bookId'].':'.$s['startedAt'], 'book' => $s['bookId'], 'end' => $end, 'gold' => Book::whereKey($s['bookId'])->value('access') === 'GOLD', 'recent' => $end->isAfter($now->copy()->subDays(2)),
                        'ms' => max(0, $end->getTimestampMs() - $start->getTimestampMs()), 'minutes' => intdiv(max(0, $end->getTimestamp() - $start->getTimestamp()), 60),
                    ];
                }
            }
        });
        if ($fresh !== []) {
            DB::table('user_banner_preferences')->where('user_id', $userId)->delete();
        }
        $ledger = app(\App\Services\Accounting\ListeningLedger::class);
        foreach ($fresh as $f) {
            $ledger->record($userId, \App\Support\CurrentInstall::id(), 'READ', 'BOOK', $f['book'], null, $f['gold'], $f['ms'], $f['end']);
        }
    }

    public static function readingMinutes(string $userId): int
    {
        $millis = 0;
        $through = 0;
        foreach (ReadingSession::where('user_id', $userId)->orderBy('started_at')->select('started_at', 'ended_at')->cursor() as $s) {
            $end = $s->ended_at->getTimestampMs();
            $millis += max(0, $end - max($through, $s->started_at->getTimestampMs()));
            $through = max($through, $end);
        }

        return (int) round($millis / 60000);
    }

    public function stats(string $userId): array
    {
        return [
            'totalBooksFinished' => LibraryEntry::where('user_id', $userId)->where('status', 'FINISHED')->count(),
            'totalPagesRead' => (int) ReadingSession::where('user_id', $userId)->sum('pages_read'),
            'totalMinutesRead' => self::readingMinutes($userId),
            'currentStreakDays' => $this->streak($userId),
        ];
    }

    /** Consecutive UTC days with reading, counting back from today (or yesterday if today has none yet). */
    private function streak(string $userId): int
    {
        $days = ReadingSession::where('user_id', $userId)->orderByDesc('started_at')->limit(5000)->get(['started_at'])
            ->map(fn ($s) => $s->started_at->copy()->utc()->toDateString())->unique()->values()->all();
        $today = Carbon::now('UTC')->toDateString();
        $yesterday = Carbon::now('UTC')->subDay()->toDateString();
        if ($days === [] || ($days[0] !== $today && $days[0] !== $yesterday)) {
            return 0;
        }
        $cursor = Carbon::parse($days[0], 'UTC');
        $streak = 0;
        foreach ($days as $day) {
            if ($day === $cursor->toDateString()) {
                $streak++;
                $cursor->subDay();
            } elseif ($day < $cursor->toDateString()) {
                break;
            }
        }

        return $streak;
    }

    private function matchOrCreate(array $meta): Book
    {
        $probe = new Book();
        $probe->title = trim($meta['title']);
        $probe->author = isset($meta['author']) && trim((string) $meta['author']) !== '' ? trim($meta['author']) : null;
        $probe->refreshNormalizedKey();
        foreach (Book::where('normalized_key', $probe->normalized_key)->orderBy('created_at')->get() as $candidate) {
            if ($candidate->origin === 'COMMUNITY' || $candidate->status === 'PUBLISHED') {
                if ($candidate->page_count === null && ($meta['pageCount'] ?? null) !== null && $candidate->origin === 'COMMUNITY') {
                    $candidate->page_count = $meta['pageCount'];
                    $candidate->save();
                }

                return $candidate;
            }
        }
        $probe->origin = 'COMMUNITY';
        $probe->status = 'PUBLISHED';
        $probe->page_count = $meta['pageCount'] ?? null;
        $probe->save();

        return $probe;
    }

    private function recordTransition(LibraryEntry $entry, ?string $before): void
    {
        $type = match ($entry->status) {
            'READING' => in_array($before, ['ABANDONED', 'READING'], true) ? 'READING' : 'STARTED',
            'FINISHED' => 'FINISHED',
            default => null,
        };
        if ($type === null) {
            return;
        }
        FeedEvent::create([
            'user_id' => $entry->user_id, 'book_id' => $entry->book_id, 'type' => $type,
            'progress_percent' => $entry->progress_percent,
        ]);
    }

    private function dto(LibraryEntry $e, Book $book): array
    {
        return Util::compact([
            'id' => $e->id,
            'book' => $this->presenter->meta($book),
            'status' => $e->status,
            'rating' => $e->rating,
            'progressPercent' => $e->progress_percent,
            'currentPage' => $e->current_page,
            'updatedAt' => Util::ms($e->updated_at),
        ]);
    }
}
