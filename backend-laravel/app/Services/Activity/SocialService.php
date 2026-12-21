<?php

namespace App\Services\Activity;

use App\Models\Book;
use App\Models\FeedEvent;
use App\Models\LibraryEntry;
use App\Models\User;
use App\Services\Catalog\BookPresenter;
use App\Services\Identity\UserLookup;
use App\Support\ApiException;
use App\Support\PublicUrls;
use App\Support\Util;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Public profiles, follows and the feed. Only readers who chose "public" are ever visible. */
class SocialService
{
    private const FEED_PAGE = 20;

    public function __construct(private readonly BookPresenter $presenter)
    {
    }

    public function reader(?string $viewerId, string $username): array
    {
        $user = UserLookup::byUsername($username);
        if ($user === null || (! $user->is_public && $viewerId !== $user->id) || ! $user->enabled) {
            throw ApiException::notFound('READER_NOT_FOUND', 'Reader not found');
        }

        $rows = DB::table('library_entries as e')->join('books as b', 'b.id', '=', 'e.book_id')
            ->where('e.user_id', $user->id)->where('e.status', 'FINISHED')
            ->where('b.origin', 'CATALOG')->where('b.status', 'PUBLISHED')
            ->orderByDesc('e.updated_at')->limit(60)
            ->get(['b.*', 'e.rating as entry_rating', 'e.updated_at as finished_at']);
        $books = Book::hydrate($rows->map(fn ($r) => (array) $r)->all());

        // their page looks like the app's own «نمایه»: gold or not, how long they have read, who follows them
        // Only published catalog books are shared. Private imports stay private.
        $reading = Book::query()->join('library_entries as e', 'e.book_id', '=', 'books.id')
            ->where('e.user_id', $user->id)->where('e.status', 'READING')
            ->where('books.origin', 'CATALOG')->where('books.status', 'PUBLISHED')
            ->orderByDesc('e.updated_at')->limit(30)->get(['books.*', 'e.progress_percent']);
        $visibleIds = $reading->pluck('id')->merge($books->pluck('id'))->unique();
        $through = [];
        $secondsByBook = [];
        foreach (\App\Models\ReadingSession::where('user_id', $user->id)->whereIn('book_id', $visibleIds)
            ->orderBy('started_at')->cursor() as $session) {
            $id = $session->book_id;
            $end = $session->ended_at->getTimestampMs();
            $last = $through[$id] ?? 0;
            $secondsByBook[$id] = ($secondsByBook[$id] ?? 0)
                + max(0, $end - max($last, $session->started_at->getTimestampMs())) / 1000;
            $through[$id] = max($last, $end);
        }
        $reviews = DB::table('book_reviews')->where('user_id', $user->id)->where('hidden', false)
            ->whereIn('book_id', $books->pluck('id'))->pluck('body', 'book_id');

        $publishedBooks = Book::query()->where('origin', 'CATALOG')->where('status', 'PUBLISHED')
            ->where(fn ($publisher) => $publisher->where('user_publisher_id', $user->id)
                ->orWhere(fn ($legacy) => $legacy->whereNull('user_publisher_id')->whereExists(function ($audit) use ($user) {
                $audit->selectRaw('1')->from('audit_log as publication')
                    ->whereColumn('publication.entity_id', 'books.id')
                    ->where('publication.entity_type', 'Book')->where('publication.action', 'BOOK_PUBLISHED')
                    ->where('publication.actor_id', $user->id)
                    ->whereNotExists(fn ($later) => $later->selectRaw('1')->from('audit_log as later')
                        ->whereColumn('later.entity_id', 'publication.entity_id')
                        ->where('later.entity_type', 'Book')->where('later.action', 'BOOK_PUBLISHED')
                        ->whereColumn('later.occurred_at', '>', 'publication.occurred_at'));
            })))->orderByDesc('updated_at')->get();
        $publishedVoices = \App\Models\VoiceWork::where('creator_id', $user->id)->where('status', 'PUBLISHED')
            ->orderByDesc('published_at')->get();
        $publicFollowers = User::query()->join('follows', 'follows.follower_id', '=', 'users.id')
            ->where('follows.followee_id', $user->id)->where('users.is_public', true)
            ->where('users.enabled', true)->orderByDesc('follows.created_at')->get(['users.*']);
        $business = app(\App\Services\Business\BusinessService::class)
            ->publicCard($user->id, \App\Support\Region::current()['language'] === 'en');
        $extra = [
            'business' => $business,
            'isAi' => (bool) $user->is_ai,
            'publicFollowers' => $this->readers($viewerId, $publicFollowers),
            'publishedBooks' => $publishedBooks->map(fn (Book $book) => $this->presenter->meta($book))->all(),
            'publishedVoices' => $publishedVoices->map(fn ($work) => [
                'id' => $work->id,
                'title' => $work->title,
                'coverUrl' => $work->cover_key === null ? null : PublicUrls::api("/voices/{$work->id}/cover?v={$work->cover_version}"),
            ])->all(),
            'readingBooks' => $reading->map(fn (Book $book) => $this->presenter->meta($book)
                + ['readingProgress' => $book->progress_percent === null ? null : (float) $book->progress_percent,
                    'readingMinutes' => (int) round(($secondsByBook[$book->id] ?? 0) / 60)])->values()->all(),
            'isGold' => app(\App\Services\Commerce\PremiumService::class)->isActive(null, $user->id),
            'bookReviews' => DB::table('book_reviews as r')->join('books as b', 'b.id', '=', 'r.book_id')
                ->where('r.user_id', $user->id)->where('r.hidden', false)->whereNotNull('r.body')
                ->where('b.origin', 'CATALOG')->where('b.status', 'PUBLISHED')
                ->orderByDesc('r.updated_at')->limit(60)->get(['b.title', 'r.book_id as bookId', 'r.body']),
            'highlights' => DB::table('public_book_highlights as h')->join('books as b', 'b.id', '=', 'h.book_id')
                ->where('h.user_id', $user->id)->whereNull('h.parent_id')
                ->where('b.origin', 'CATALOG')->where('b.status', 'PUBLISHED')
                ->select(['b.title', 'h.page', 'h.body', 'h.id', 'h.book_id as bookId', 'h.edition_hash as edition'])
                ->when($viewerId === $user->id, fn ($query) => $query
                    ->selectSub(DB::table('public_highlight_likes')->selectRaw('count(*)')->whereColumn('highlight_id', 'h.id'), 'likes')
                    ->selectSub(DB::table('public_highlight_likes')->selectRaw('count(*)')->whereColumn('highlight_id', 'h.id')
                        ->where('user_id', $viewerId), 'viewer_likes'))
                ->orderByDesc('h.created_at')->limit(60)->get()->map(function ($note) {
                    if (isset($note->viewer_likes)) {
                        $note->liked = (bool) $note->viewer_likes;
                        unset($note->viewer_likes);
                    }
                    return $note;
                }),
            'joinedAt' => Util::ms($user->created_at),
            'readingMinutes' => LibraryService::readingMinutes($user->id),
            'followers' => DB::table('follows')->where('followee_id', $user->id)->count(),
        ];

        // the books they finished, newest first; a book of the store can be opened from their page
        $profile = $this->readers($viewerId, collect([$user]))[0];
        if ($business !== null) {
            $brand = DB::table('business_profiles')->where('user_id', $user->id)->where('enabled', true)->value('brand_name');
            $profile['displayName'] = $user->publicDisplayName($brand ?: null);
        }
        $profile['isViewer'] = $viewerId === $user->id;
        unset($profile['currentlyReading']);
        return $profile + $extra + ['finishedBooks' => $books->map(fn (Book $b) => Util::compact(
            $this->presenter->meta($b) + [
                'readingMinutes' => (int) round(($secondsByBook[$b->id] ?? 0) / 60),
                'review' => $reviews[$b->id] ?? null,
                'rating' => $b->entry_rating === null ? null : (int) $b->entry_rating,
                'finishedAt' => Util::ms(Carbon::parse((string) $b->finished_at, 'UTC')),
                'inStore' => $b->isPublishedInStore() ?: null,
            ],
        ))->values()->all()];
    }

    public function follow(string $viewerId, string $targetId): void
    {
        if ($viewerId === $targetId) {
            throw ApiException::invalid('CANNOT_FOLLOW_SELF', 'You cannot follow yourself');
        }
        $target = Str::isUuid($targetId) ? User::find($targetId) : null;
        if ($target === null || ! $target->is_public || ! $target->enabled) {
            throw ApiException::notFound('READER_NOT_FOUND', 'Reader not found');
        }
        $followed = DB::table('follows')->insertOrIgnore([
            'follower_id' => $viewerId, 'followee_id' => $targetId, 'created_at' => Carbon::now()->format('Y-m-d H:i:s.u'),
        ]);
        if ($followed) {
            try {
                $actor = User::find($viewerId);
                app(\App\Services\Notifications\PushService::class)->sendToUser(
                    $targetId, 'دنبال‌کنندهٔ تازه', ($actor?->display_name ?: $actor?->username ?: 'یک کاربر ورق').' شما را دنبال کرد.',
                );
            } catch (\Throwable $error) {
                report($error);
            }
        }
    }

    public function unfollow(string $viewerId, string $targetId): void
    {
        DB::table('follows')->where('follower_id', $viewerId)->where('followee_id', $targetId)->delete();
    }

    public function readersOfBook(string $viewerId, string $bookId): array
    {
        $book = Str::isUuid($bookId) ? Book::find($bookId) : null;
        if ($book === null || (\App\Services\Catalog\CatalogService::isPrivatePreparationDraft($book)
            && ! \App\Services\Catalog\CatalogService::canPreviewBook($book, $viewerId))) {
            throw ApiException::notFound('BOOK_NOT_FOUND', 'Book not found');
        }
        $recent = Carbon::now('UTC')->subDays(14)->format('Y-m-d H:i:s.u');
        $entries = LibraryEntry::query()
            ->join('users', 'users.id', '=', 'library_entries.user_id')
            ->where('library_entries.book_id', $bookId)->where('users.is_public', true)->where('users.enabled', true)
            ->orderByRaw("case when library_entries.status = 'READING' and library_entries.updated_at >= ? then 0
                when library_entries.status = 'FINISHED' then 1 when library_entries.status = 'READING' then 2
                when library_entries.status = 'ABANDONED' then 4 else 3 end", [$recent])
            ->orderByDesc('library_entries.updated_at')->orderBy('library_entries.user_id')
            ->get(['library_entries.user_id', 'library_entries.status', 'library_entries.current_page', 'library_entries.updated_at']);
        $readerIds = $entries->pluck('user_id')->unique()->values();
        $timeByReader = [];
        $lastEndByReader = [];
        foreach (DB::table('reading_sessions')->where('book_id', $bookId)->whereIn('user_id', $readerIds)
            ->orderBy('user_id')->orderBy('started_at')->select('user_id', 'started_at', 'ended_at')->cursor() as $session) {
            $id = $session->user_id;
            $start = Carbon::parse($session->started_at, 'UTC')->getTimestampMs();
            $end = Carbon::parse($session->ended_at, 'UTC')->getTimestampMs();
            $lastEnd = $lastEndByReader[$id] ?? 0;
            $timeByReader[$id] = ($timeByReader[$id] ?? 0) + max(0, $end - max($start, $lastEnd));
            $lastEndByReader[$id] = max($lastEnd, $end);
        }
        $users = $this->readers($viewerId, User::whereIn('id', $readerIds)->get());
        $byId = collect($users)->keyBy('id');
        $position = array_flip($entries->pluck('user_id')->all());
        $result = $entries->filter(fn ($entry) => $byId->has($entry->user_id))->map(fn ($entry) => $byId[$entry->user_id] + [
            'bookReadingStatus' => $entry->status,
            'bookCurrentPage' => $entry->status === 'READING' && $entry->current_page !== null ? $entry->current_page + 1 : null,
            'bookReadingRecent' => $entry->status === 'READING' && $entry->updated_at->gte($recent),
            'isViewer' => $entry->user_id === $viewerId,
        ]);
        return $result->sort(function (array $a, array $b) use ($timeByReader, $position) {
            $byTime = ($timeByReader[$b['id']] ?? 0) <=> ($timeByReader[$a['id']] ?? 0);
            return $byTime !== 0 ? $byTime : (($position[$a['id']] ?? PHP_INT_MAX) <=> ($position[$b['id']] ?? PHP_INT_MAX));
        })->values()->all();
    }

    public function feed(string $viewerId, ?string $cursor): array
    {
        $followees = DB::table('follows')->where('follower_id', $viewerId)->pluck('followee_id')->all();
        if ($followees === []) {
            return ['items' => []];
        }
        $ts = Carbon::now()->addDay()->format('Y-m-d H:i:s.u');
        $id = 'ffffffff-ffff-ffff-ffff-ffffffffffff';
        if ($cursor !== null && $cursor !== '') {
            $decoded = base64_decode(strtr($cursor, '-_', '+/'), true);
            $parts = $decoded === false ? [] : explode('_', $decoded, 2);
            if (count($parts) !== 2 || ! ctype_digit($parts[0]) || ! Str::isUuid($parts[1])) {
                throw ApiException::invalid('INVALID_CURSOR', 'Invalid cursor');
            }
            $ts = Carbon::createFromTimestampUTC(intdiv((int) $parts[0], 1_000_000))
                ->setMicroseconds((int) $parts[0] % 1_000_000)->format('Y-m-d H:i:s.u');
            $id = strtolower($parts[1]);
        }
        $events = FeedEvent::query()
            ->join('users', 'users.id', '=', 'feed_events.user_id')
            ->whereIn('feed_events.user_id', $followees)->where('users.is_public', true)->where('users.enabled', true)
            ->where(function ($w) use ($ts, $id) {
                $w->where('feed_events.created_at', '<', $ts)
                    ->orWhere(fn ($e) => $e->where('feed_events.created_at', '=', $ts)->where('feed_events.id', '<', $id));
            })
            ->orderByDesc('feed_events.created_at')->orderByDesc('feed_events.id')
            ->select('feed_events.*')->limit(self::FEED_PAGE + 1)->get();
        $more = $events->count() > self::FEED_PAGE;
        $page = $more ? $events->take(self::FEED_PAGE) : $events;

        $authors = User::whereIn('id', $page->pluck('user_id')->unique())->get();
        $booksById = Book::with('categories')->whereIn('id', $page->pluck('book_id')->unique())->get()->keyBy('id');
        $readers = collect($this->readers($viewerId, $authors))->keyBy('id');
        $items = $page->map(fn (FeedEvent $e) => Util::compact([
            'id' => $e->id,
            'reader' => $readers[$e->user_id],
            'book' => $this->presenter->meta($booksById[$e->book_id]),
            'type' => $e->type,
            'progressPercent' => $e->progress_percent,
            'createdAt' => Util::ms($e->created_at),
        ]))->values()->all();
        $next = null;
        if ($more) {
            $last = $page->last();
            $micros = $last->created_at->getTimestamp() * 1_000_000 + (int) $last->created_at->micro;
            $next = rtrim(strtr(base64_encode($micros.'_'.$last->id), '+/', '-_'), '=');
        }

        return Util::compact(['items' => $items, 'nextCursor' => $next]);
    }

    /** @param  \Illuminate\Support\Collection<int, User>  $list */
    /** [$viewerId] null: someone without an account, who follows nobody. */
    private function readers(?string $viewerId, $list): array
    {
        if ($list->isEmpty()) {
            return [];
        }
        $ids = $list->pluck('id')->all();
        $finished = LibraryEntry::whereIn('user_id', $ids)->where('status', 'FINISHED')->groupBy('user_id')
            ->select('user_id', DB::raw('count(*) as n'))->pluck('n', 'user_id');
        $followed = $viewerId === null ? collect() : DB::table('follows')->where('follower_id', $viewerId)->whereIn('followee_id', $ids)->pluck('followee_id')->flip();
        $reading = Book::with('categories')->whereIn('id', $list->pluck('currently_reading_book_id')->filter()->all())->get()->keyBy('id');

        return $list->map(fn (User $u) => Util::compact([
            'id' => $u->id,
            'username' => $u->username,
            'displayName' => $u->publicDisplayName(),
            'bio' => $u->bio,
            'goldUntil' => app(\App\Services\Commerce\PremiumService::class)->publicGoldUntil($u->id),
            'avatarUrl' => $u->avatar_key === null ? null : PublicUrls::avatar($u->id),
            'currentlyReading' => $u->currently_reading_book_id !== null && $reading->has($u->currently_reading_book_id)
                ? $this->presenter->meta($reading[$u->currently_reading_book_id]) : null,
            'booksFinished' => (int) ($finished[$u->id] ?? 0),
            'isFollowedByMe' => $followed->has($u->id),
        ]))->values()->all();
    }
}
