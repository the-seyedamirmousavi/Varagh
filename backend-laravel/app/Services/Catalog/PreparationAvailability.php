<?php

namespace App\Services\Catalog;

use App\Models\Book;
use App\Support\ApiException;
use Carbon\Carbon;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class PreparationAvailability
{
    public const GOLD_DAYS = 15;

    private function requests(): Builder
    {
        return DB::table('book_preparation_requests as r')->join('library_entries as e', 'e.id', '=', 'r.entry_id');
    }

    /** Public workflow state, independent of which account requested a language. */
    public function active(?string $bookId = null, ?string $language = null, bool $publicOnly = true): array
    {
        $rows = $this->requests()->join('books as b', 'b.id', '=', 'e.book_id')
            ->leftJoin('studio_book_work as w', function ($join) {
                $join->on('w.book_id', '=', 'e.book_id')->on('w.preparation_language', '=', 'r.language')
                    ->on('w.target_edition', '=', 'r.target_edition')->where('w.lease_until', '>', now());
            })
            ->whereNull('r.completed_at')->where('b.origin', 'CATALOG')->whereNull('b.user_publisher_id')
            ->when($publicOnly, fn ($q) => $q->where('b.status', 'PUBLISHED'))
            ->when($bookId !== null, fn ($q) => $q->where('e.book_id', $bookId))
            ->when($language !== null, fn ($q) => $q->where('r.language', $language))
            ->groupBy('e.book_id', 'r.language')
            ->select('e.book_id', 'r.language')->selectRaw('MAX(w.preparation_stage) AS stage, MAX(CASE WHEN w.lease_id IS NULL THEN 0 ELSE 1 END) AS leased')
            ->get();

        return $rows->map(fn ($row) => [
            'bookId' => $row->book_id, 'language' => $row->language,
            'status' => $row->stage ?? ($row->leased ? 'ASSIGNED' : 'REQUESTED'),
        ])->all();
    }

    /** Only versions produced through the preparation queue receive a timed Gold window. */
    public function goldWindows(Book $book): array
    {
        if ($book->user_publisher_id !== null) {
            return [];
        }

        return DB::table('book_preparation_releases')->where('book_id', $book->id)->pluck('completed_at', 'language')
            ->map(fn ($completed) => Carbon::parse($completed)->addDays(self::GOLD_DAYS)->getTimestampMs())
            ->all();
    }

    public function goldOnlyUntil(Book $book, array $windows, string $language): ?int
    {
        $deadline = max($windows[$language] ?? 0, $book->gold_only_until?->getTimestampMs() ?? 0);

        return $deadline > 0 ? $deadline : null;
    }

    public function assertDownloadable(Book $book, string $language, ?int $goldOnlyUntil, bool $gold): void
    {
        if ($book->user_publisher_id !== null) {
            return;
        }
        if ($this->requests()->where('e.book_id', $book->id)->where('r.language', $language)->whereNull('r.completed_at')->exists()) {
            throw ApiException::conflict('PREPARATION_IN_PROGRESS', 'This edition is still being prepared');
        }
        if (! $gold && $goldOnlyUntil !== null && $goldOnlyUntil > now()->getTimestampMs()) {
            throw ApiException::forbidden('TRANSLATION_EARLY_ACCESS', 'This edition is temporarily available to Gold members');
        }
    }
}
