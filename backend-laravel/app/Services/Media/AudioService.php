<?php

namespace App\Services\Media;

use App\Models\AudioTrack;
use App\Models\Book;
use App\Services\Commerce\EntitlementService;
use App\Services\Storage\StorageService;
use App\Support\ApiException;
use App\Support\PublicUrls;
use App\Support\Util;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Audiobook delivery for entitled readers.
 *
 * Progress conflict strategy: the position with the newest clientUpdatedAt wins (last write wins by when
 * the listening happened, not by when the request arrived), so an offline device that syncs late cannot
 * overwrite a newer position from another device. Timestamps in the future are clamped to now + 5 min to
 * limit the damage of a wrong device clock.
 */
class AudioService
{
    private const MAX_CLOCK_SKEW_SECONDS = 300;

    private const POSITION_TOLERANCE_MS = 5000;

    /** The placeholder timestamp of a row that was created but never really saved. */
    private const EPOCH = '1970-01-01 00:00:00.000000';

    public function __construct(
        private readonly EntitlementService $access,
        private readonly StorageService $storage,
    ) {
    }

    /** Entitlement check plus "does this book actually have an audiobook". */
    private function requireAudio(?string $userId, string $bookId): Book
    {
        $book = $this->access->requireAccessOrFree($userId, $bookId);
        if (! $book->audiobookAvailable()) {
            throw ApiException::notFound('AUDIO_NOT_AVAILABLE', 'This book has no audiobook');
        }

        return $book;
    }

    public function manifest(?string $userId, string $bookId): array
    {
        $book = $this->requireAudio($userId, $bookId);
        $tracks = AudioTrack::with('chapters')->where('book_id', $bookId)->orderBy('position')->get()->map(fn (AudioTrack $t) => [
            'id' => $t->id,
            'position' => $t->position,
            'title' => $t->title,
            'durationMs' => (int) $t->duration_ms,
            'sizeBytes' => (int) $t->size_bytes,
            'contentType' => $t->content_type,
            'streamUrl' => PublicUrls::api("/books/{$bookId}/audio/tracks/{$t->id}/stream"),
            'chapters' => $t->chapters->map(fn ($c) => ['title' => $c->title, 'startMs' => (int) $c->start_ms])->all(),
        ])->all();

        return Util::compact([
            'bookId' => $bookId,
            'totalDurationMs' => (int) $book->audio_total_duration_ms,
            'tracks' => $tracks,
            'progress' => $userId === null ? null : $this->current($userId, $bookId),
        ]);
    }

    /** @return array{path: string, contentType: string, sizeBytes: int, sha256: string} */
    public function track(?string $userId, string $bookId, string $trackId): array
    {
        $this->requireAudio($userId, $bookId);
        $track = (Str::isUuid($trackId) ? AudioTrack::where('id', $trackId)->where('book_id', $bookId)->first() : null)
            ?? throw ApiException::notFound('TRACK_NOT_FOUND', 'Track not found');

        return [
            'path' => $this->storage->path($track->storage_key),
            'contentType' => $track->content_type,
            'sizeBytes' => (int) $track->size_bytes,
            'sha256' => $track->sha256,
        ];
    }

    public function current(string $userId, string $bookId): ?array
    {
        $row = DB::table('audio_progress')->where('user_id', $userId)->where('book_id', $bookId)->first();

        return $row === null || $row->client_updated_at <= self::EPOCH ? null : $this->toDto($row);
    }

    public function getProgress(string $userId, string $bookId): ?array
    {
        $this->requireAudio($userId, $bookId);

        return $this->current($userId, $bookId);
    }

    /** @return array{applied: bool, progress: array} */
    public function saveProgress(string $userId, string $bookId, string $trackId, int $positionMs, bool $completed, ?int $clientUpdatedAt, int $listenedMs = 0): array
    {
        $book = $this->requireAudio($userId, $bookId);
        if ($listenedMs > 0 && Str::isUuid($trackId) && AudioTrack::where('id', $trackId)->where('book_id', $bookId)->exists()) {
            $listenedMs = min($listenedMs, 10 * 60 * 1000); // one save covers at most ten minutes
            app(\App\Services\Accounting\ListeningLedger::class)->record($userId, \App\Support\CurrentInstall::id(), 'LISTEN', 'BOOK', $bookId, null, $book->isGold(), $listenedMs);
        }
        $track = (Str::isUuid($trackId) ? AudioTrack::where('id', $trackId)->where('book_id', $bookId)->first() : null)
            ?? throw ApiException::invalid('INVALID_TRACK', 'The track does not belong to this book');
        $now = Carbon::now();
        $maxAllowed = $now->copy()->addSeconds(self::MAX_CLOCK_SKEW_SECONDS);
        $clientTime = $clientUpdatedAt === null ? $now->copy() : Carbon::createFromTimestampMsUTC($clientUpdatedAt);
        if ($clientTime->isAfter($maxAllowed)) {
            $clientTime = $maxAllowed;
        }
        if ($clientTime->getTimestampMs() <= 0) {
            throw ApiException::invalid('INVALID_TIMESTAMP', 'clientUpdatedAt must be a positive epoch time');
        }
        $position = min($positionMs, (int) $track->duration_ms + self::POSITION_TOLERANCE_MS);

        return DB::transaction(function () use ($userId, $bookId, $track, $position, $completed, $clientTime, $now) {
            // Create the (user, book) row if it does not exist yet, race-free; the placeholder carries the
            // epoch as its client timestamp, so the first real save always wins over it.
            DB::table('audio_progress')->insertOrIgnore([
                'user_id' => $userId, 'book_id' => $bookId, 'track_id' => null, 'position_ms' => 0, 'completed' => false,
                'client_updated_at' => self::EPOCH, 'updated_at' => $now->format('Y-m-d H:i:s.u'),
            ]);
            $row = DB::table('audio_progress')->where('user_id', $userId)->where('book_id', $bookId)->lockForUpdate()->first();
            if (! ($clientTime->format('Y-m-d H:i:s.u') > $row->client_updated_at)) {
                return ['applied' => false, 'progress' => $this->toDto($row)];
            }
            DB::table('audio_progress')->where('user_id', $userId)->where('book_id', $bookId)->update([
                'track_id' => $track->id, 'position_ms' => $position, 'completed' => $completed,
                'client_updated_at' => $clientTime->format('Y-m-d H:i:s.u'), 'updated_at' => $now->format('Y-m-d H:i:s.u'),
            ]);
            $row = DB::table('audio_progress')->where('user_id', $userId)->where('book_id', $bookId)->first();

            return ['applied' => true, 'progress' => $this->toDto($row)];
        });
    }

    /** The reader's listening history, most recent first (placeholder rows without a real save are skipped). */
    public function history(string $userId, int $page, int $size): array
    {
        $page = Util::clampPage($page);
        $size = Util::clampSize($size, 50);
        $query = DB::table('audio_progress')->where('user_id', $userId)->where('client_updated_at', '>', self::EPOCH)->orderByDesc('updated_at');
        $total = (clone $query)->count();
        $rows = $query->forPage($page + 1, $size)->get();
        $books = Book::whereIn('id', $rows->pluck('book_id'))->get()->keyBy('id');
        $items = $rows->map(function ($r) use ($books) {
            $b = $books[$r->book_id] ?? null;

            return [
                'bookId' => $r->book_id,
                'title' => $b?->title,
                'author' => $b?->author,
                'coverUrl' => $b !== null && $b->has_cover ? PublicUrls::cover($b->id, (int) $b->content_version) : null,
                'totalDurationMs' => $b === null ? 0 : (int) $b->audio_total_duration_ms,
                'progress' => $this->toDto($r),
            ];
        })->all();

        return Util::page($items, $page, $size, $total);
    }

    private function toDto(object $p): array
    {
        return Util::compact([
            'bookId' => $p->book_id,
            'trackId' => $p->track_id,
            'positionMs' => (int) $p->position_ms,
            'completed' => (bool) $p->completed,
            'updatedAt' => Carbon::parse($p->client_updated_at, 'UTC')->getTimestampMs(),
        ]);
    }
}
