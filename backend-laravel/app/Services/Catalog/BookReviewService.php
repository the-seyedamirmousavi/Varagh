<?php

namespace App\Services\Catalog;

use App\Models\Book;
use App\Models\User;
use App\Support\ApiException;
use App\Support\PublicUrls;
use App\Support\Util;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * «نظر خواننده‌ها» for store books: each reader gives a book stars (1-5) and, if they like, a few words; writing it again
 * replaces their earlier one. Everyone can read the reviews; writing needs an account. A review reported by
 * [hide_after_reports] readers is hidden until an admin looks (its writer still sees it).
 */
final class BookReviewService
{
    private const FORMAT = 'Y-m-d H:i:s.u';

    public const REASONS = ['SPAM', 'INAPPROPRIATE', 'SPOILER', 'OTHER'];

    public function __construct(private readonly CatalogService $catalog)
    {
    }

    /**
     * The book's reviews, newest with words first, and the viewer's own.
     *
     * @return array{average: ?float, count: int, stars: array<int, int>, mine: ?array, items: list<array>}
     */
    public function list(string $bookId, ?string $viewer, int $limit = 50): array
    {
        $book = $this->catalog->visibleBookForReader($bookId, $viewer);
        $rows = DB::table('book_reviews')->where('book_id', $book->id)
            ->where(fn ($q) => $q->where('hidden', false)->when($viewer !== null, fn ($w) => $w->orWhere('user_id', $viewer)))
            ->orderByRaw('case when body is null then 1 else 0 end')->orderByDesc('updated_at')->limit(min(max($limit, 1), 200))->get();
        $users = User::whereIn('id', $rows->pluck('user_id')->unique()->all())->get()->keyBy('id');
        $present = fn ($r) => Util::compact([
            'id' => $r->id, 'stars' => (int) $r->stars, 'body' => $r->body,
            'createdAt' => Carbon::parse((string) $r->created_at, 'UTC')->getTimestampMs(),
            'updatedAt' => Carbon::parse((string) $r->updated_at, 'UTC')->getTimestampMs(),
            'author' => ($u = $users->get($r->user_id)) ? $this->author($u) : null,
            'mine' => $viewer !== null && $r->user_id === $viewer, 'hidden' => (bool) $r->hidden ?: null,
        ]);
        $mine = $viewer === null ? null : DB::table('book_reviews')->where('book_id', $book->id)->where('user_id', $viewer)->first();
        $stars = DB::table('book_reviews')->where('book_id', $book->id)->where('hidden', false)->where('stars', '>', 0)
            ->groupBy('stars')->selectRaw('stars, count(*) as n')->pluck('n', 'stars');

        return [
            'average' => $book->rating_count > 0 ? round($book->rating_sum / $book->rating_count, 1) : null,
            'count' => (int) $book->rating_count,
            'stars' => collect([5, 4, 3, 2, 1])->mapWithKeys(fn ($s) => [$s => (int) ($stars[$s] ?? 0)])->all(),
            'mine' => $mine === null ? null : $present($mine),
            'items' => $rows->map($present)->values()->all(),
        ];
    }

    /** The reader's review of the book (a new one, or replacing theirs). */
    public function save(string $userId, string $bookId, int $stars, ?string $body): array
    {
        if ($stars < 1 || $stars > 5) {
            throw ApiException::invalid('INVALID_STARS', 'Stars from 1 to 5');
        }
        return $this->saveEntry($userId, $bookId, $stars, $body);
    }

    public function saveAiNote(User $actor, string $bookId, string $body): array
    {
        abort_unless($actor->is_ai && $actor->enabled, 403);
        if (trim($body) === '') {
            throw ApiException::invalid('INVALID_BODY', 'An informational note requires text');
        }

        return $this->saveEntry($actor->id, $bookId, 0, $body);
    }

    private function saveEntry(string $userId, string $bookId, int $stars, ?string $body): array
    {
        $book = $this->catalog->visibleBookForReader($bookId, $userId);
        $body = $body === null ? null : trim($body);
        if ($body !== null && mb_strlen($body) > 2000) {
            throw ApiException::invalid('INVALID_BODY', 'A review of up to 2000 characters');
        }
        $body = $body === '' ? null : $body;
        $now = Carbon::now('UTC')->format(self::FORMAT);
        DB::transaction(function () use ($book, $userId, $stars, $body, $now) {
            $old = DB::table('book_reviews')->where('book_id', $book->id)->where('user_id', $userId)->lockForUpdate()->first();
            if ($old !== null) {
                DB::table('book_reviews')->where('id', $old->id)->update(['stars' => $stars, 'body' => $body, 'updated_at' => $now]);
                if (! $old->hidden) {
                    $countChange = (int) ($stars > 0) - (int) ($old->stars > 0);
                    Book::whereKey($book->id)->update([
                        'rating_count' => DB::raw('rating_count + ('.$countChange.')'),
                        'rating_sum' => DB::raw('rating_sum + ('.($stars - (int) $old->stars).')'),
                    ]);
                }

                return;
            }
            DB::table('book_reviews')->insert(['id' => (string) Str::uuid(), 'book_id' => $book->id, 'user_id' => $userId, 'stars' => $stars,
                'body' => $body, 'hidden' => false, 'open_reports' => 0, 'created_at' => $now, 'updated_at' => $now]);
            if ($stars > 0) {
                Book::whereKey($book->id)->update(['rating_count' => DB::raw('rating_count + 1'), 'rating_sum' => DB::raw('rating_sum + '.$stars)]);
            }
        });

        return $this->list($book->id, $userId);
    }

    /** Removes the reader's own review of the book. */
    public function deleteMine(string $userId, string $bookId): array
    {
        $book = $this->catalog->visibleBookForReader($bookId, $userId);
        $review = DB::table('book_reviews')->where('book_id', $book->id)->where('user_id', $userId)->first();
        if ($review !== null) {
            $this->remove($review);
        }

        return $this->list($book->id, $userId);
    }

    /** A reader reports someone else's review; enough reports hide it until an admin decides. */
    public function report(string $userId, string $reviewId, string $reason): void
    {
        $reason = strtoupper($reason);
        if (! in_array($reason, self::REASONS, true)) {
            throw ApiException::invalid('INVALID_REASON', 'reason must be SPAM, INAPPROPRIATE, SPOILER or OTHER');
        }
        $review = Str::isUuid($reviewId) ? DB::table('book_reviews')->where('id', $reviewId)->first() : null;
        if ($review === null) {
            throw ApiException::notFound('REVIEW_NOT_FOUND', 'Not found');
        }
        if ($review->user_id === $userId) {
            throw ApiException::invalid('OWN_CONTENT', 'You cannot report your own review');
        }
        DB::transaction(function () use ($review, $userId, $reason) {
            $n = DB::table('book_review_reports')->insertOrIgnore(['review_id' => $review->id, 'reporter_id' => $userId, 'reason' => $reason,
                'created_at' => Carbon::now('UTC')->format(self::FORMAT)]);
            if ($n === 0) {
                return;
            }
            $open = (int) $review->open_reports + 1;
            DB::table('book_reviews')->where('id', $review->id)->update(['open_reports' => $open]);
            if ($open >= max(1, (int) config('varagh.voices.hide_after_reports', 3)) && ! $review->hidden) {
                $this->setHidden($review, true);
            }
        });
    }

    // ---------------------------------------------------------------- the panel

    /** Reviews that need an admin: reported ones first, then the newest. */
    public function forPanel(?string $bookId, int $limit = 100): array
    {
        $rows = DB::table('book_reviews as r')->join('books as b', 'b.id', '=', 'r.book_id')
            ->when($bookId, fn ($q) => $q->where('r.book_id', $bookId))
            ->orderByDesc('r.open_reports')->orderByDesc('r.created_at')->limit($limit)
            ->get(['r.*', 'b.title as book_title']);
        $users = User::whereIn('id', $rows->pluck('user_id')->unique()->all())->get()->keyBy('id');

        return $rows->map(fn ($r) => [
            'id' => $r->id, 'bookId' => $r->book_id, 'bookTitle' => $r->book_title, 'stars' => (int) $r->stars, 'body' => $r->body,
            'hidden' => (bool) $r->hidden, 'reports' => (int) $r->open_reports, 'userId' => $r->user_id,
            'user' => ($u = $users->get($r->user_id)) ? ($u->display_name ?: $u->username) : null,
            'createdAt' => Carbon::parse((string) $r->created_at, 'UTC')->getTimestampMs(),
        ])->all();
    }

    public function reportedCount(): int
    {
        return DB::table('book_reviews')->where('open_reports', '>', 0)->count();
    }

    /** The admin's decision: SHOW (the reports were wrong), HIDE, or DELETE. */
    public function decide(string $reviewId, string $action): void
    {
        $review = Str::isUuid($reviewId) ? DB::table('book_reviews')->where('id', $reviewId)->first() : null;
        if ($review === null) {
            throw ApiException::notFound('REVIEW_NOT_FOUND', 'Not found');
        }
        match (strtoupper($action)) {
            'SHOW' => DB::transaction(function () use ($review) {
                $this->setHidden($review, false);
                DB::table('book_reviews')->where('id', $review->id)->update(['open_reports' => 0]);
                DB::table('book_review_reports')->where('review_id', $review->id)->delete();
            }),
            'HIDE' => DB::transaction(function () use ($review) {
                $this->setHidden($review, true);
                DB::table('book_reviews')->where('id', $review->id)->update(['open_reports' => 0]);
            }),
            'DELETE' => $this->remove($review),
            default => throw ApiException::invalid('INVALID_ACTION', 'action must be SHOW, HIDE or DELETE'),
        };
    }

    // ---------------------------------------------------------------- helpers

    /** A hidden review does not count in the book's average. */
    private function setHidden(object $review, bool $hidden): void
    {
        $fresh = DB::table('book_reviews')->where('id', $review->id)->first();
        if ($fresh === null || (bool) $fresh->hidden === $hidden) {
            return;
        }
        DB::table('book_reviews')->where('id', $review->id)->update(['hidden' => $hidden]);
        if ((int) $fresh->stars === 0) {
            return;
        }
        $sign = $hidden ? -1 : 1;
        Book::whereKey($fresh->book_id)->update([
            'rating_count' => DB::raw('rating_count + '.$sign),
            'rating_sum' => DB::raw('rating_sum + '.($sign * (int) $fresh->stars)),
        ]);
    }

    private function remove(object $review): void
    {
        DB::transaction(function () use ($review) {
            $fresh = DB::table('book_reviews')->where('id', $review->id)->lockForUpdate()->first();
            if ($fresh === null) {
                return;
            }
            DB::table('book_reviews')->where('id', $fresh->id)->delete();
            if (! $fresh->hidden && $fresh->stars > 0) {
                Book::whereKey($fresh->book_id)->update([
                    'rating_count' => DB::raw('case when rating_count > 0 then rating_count - 1 else 0 end'),
                    'rating_sum' => DB::raw('rating_sum - '.(int) $fresh->stars),
                ]);
            }
        });
    }

    private function author(User $u): array
    {
        return Util::compact([
            'id' => $u->id, 'username' => $u->username,
            'displayName' => $u->publicDisplayName(),
            'goldUntil' => app(\App\Services\Commerce\PremiumService::class)->publicGoldUntil($u->id),
            'avatarUrl' => $u->avatar_key !== null && $u->is_public ? PublicUrls::avatar($u->id) : null,
        ]);
    }
}
