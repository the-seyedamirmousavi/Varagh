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

    public function reader(string $viewerId, string $username): array
    {
        $user = UserLookup::byUsername($username);
        if ($user === null || ! $user->is_public || ! $user->enabled) {
            throw ApiException::notFound('READER_NOT_FOUND', 'Reader not found');
        }

        return $this->readers($viewerId, collect([$user]))[0];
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
        DB::table('follows')->insertOrIgnore([
            'follower_id' => $viewerId, 'followee_id' => $targetId, 'created_at' => Carbon::now()->format('Y-m-d H:i:s.u'),
        ]);
    }

    public function unfollow(string $viewerId, string $targetId): void
    {
        DB::table('follows')->where('follower_id', $viewerId)->where('followee_id', $targetId)->delete();
    }

    public function readersOfBook(string $viewerId, string $bookId): array
    {
        if (! Str::isUuid($bookId) || ! Book::whereKey($bookId)->exists()) {
            throw ApiException::notFound('BOOK_NOT_FOUND', 'Book not found');
        }
        $ids = LibraryEntry::query()
            ->join('users', 'users.id', '=', 'library_entries.user_id')
            ->where('library_entries.book_id', $bookId)->where('users.is_public', true)->where('users.enabled', true)
            ->orderByDesc('library_entries.updated_at')->limit(50)->pluck('library_entries.user_id')->all();
        $users = User::whereIn('id', $ids)->get();
        $dtos = $this->readers($viewerId, $users);
        usort($dtos, fn ($a, $b) => array_search($a['id'], $ids, true) <=> array_search($b['id'], $ids, true));

        return $dtos;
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
    private function readers(string $viewerId, $list): array
    {
        if ($list->isEmpty()) {
            return [];
        }
        $ids = $list->pluck('id')->all();
        $finished = LibraryEntry::whereIn('user_id', $ids)->where('status', 'FINISHED')->groupBy('user_id')
            ->select('user_id', DB::raw('count(*) as n'))->pluck('n', 'user_id');
        $followed = DB::table('follows')->where('follower_id', $viewerId)->whereIn('followee_id', $ids)->pluck('followee_id')->flip();
        $reading = Book::with('categories')->whereIn('id', $list->pluck('currently_reading_book_id')->filter()->all())->get()->keyBy('id');

        return $list->map(fn (User $u) => Util::compact([
            'id' => $u->id,
            'username' => $u->username,
            'displayName' => $u->display_name,
            'bio' => $u->bio,
            'avatarUrl' => $u->avatar_key === null ? null : PublicUrls::avatar($u->id),
            'currentlyReading' => $u->currently_reading_book_id !== null && $reading->has($u->currently_reading_book_id)
                ? $this->presenter->meta($reading[$u->currently_reading_book_id]) : null,
            'booksFinished' => (int) ($finished[$u->id] ?? 0),
            'isFollowedByMe' => $followed->has($u->id),
        ]))->values()->all();
    }
}
