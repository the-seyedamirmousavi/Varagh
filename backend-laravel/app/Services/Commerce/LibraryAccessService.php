<?php

namespace App\Services\Commerce;

use App\Models\Book;
use App\Models\BookAsset;
use App\Models\Entitlement;
use App\Models\Order;
use App\Services\Catalog\BookPresenter;
use App\Services\Catalog\CatalogService;
use App\Support\ApiException;
use App\Support\Util;
use Illuminate\Support\Str;

/** The reader's purchased books and the "what can I do with this book" check. */
class LibraryAccessService
{
    public function __construct(private readonly BookPresenter $presenter)
    {
    }

    /** Active entitlements with the data a client needs to download or refresh its local copy. */
    public function purchases(string $userId, int $page, int $size): array
    {
        $page = Util::clampPage($page);
        $size = Util::clampSize($size, 100);
        $query = Entitlement::where('user_id', $userId)->where('status', 'ACTIVE')->orderByDesc('granted_at');
        $total = (clone $query)->count();
        $rows = $query->forPage($page + 1, $size)->get();
        $books = Book::with('categories')->whereIn('id', $rows->pluck('book_id'))->get()->keyBy('id');
        $items = $rows->map(function (Entitlement $e) use ($books) {
            $b = $books[$e->book_id];
            $pdf = BookAsset::where('book_id', $b->id)->where('kind', 'PDF')->where('active', true)->first();

            return Util::compact([
                'book' => $this->presenter->summary($b, true),
                'grantedAt' => Util::ms($e->granted_at),
                'source' => $e->source,
                'pdfSizeBytes' => $pdf?->size_bytes,
                'pdfSha256' => $pdf?->sha256,
                'contentVersion' => $b->content_version,
            ]);
        })->all();

        return Util::page($items, $page, $size, $total);
    }

    /** Eligibility and format availability for one book; file details are revealed to owners only. */
    public function access(string $userId, string $bookId): array
    {
        $book = Str::isUuid($bookId) ? Book::find($bookId) : null;
        if ($book === null) {
            throw ApiException::notFound('BOOK_NOT_FOUND', 'Book not found');
        }
        // "owned": the reader may open it now (bought before, given by an admin, free, or gold for a gold member)
        $owned = ! $book->requiresGoldMembership()
            && Entitlement::where('user_id', $userId)->where('book_id', $bookId)->where('status', 'ACTIVE')->exists();
        $blocked = ! $owned && Entitlement::where('user_id', $userId)->where('book_id', $bookId)->where('status', 'BLOCKED')->exists();
        $visible = $book->isPublishedInStore() || CatalogService::canPreviewBook($book, $userId);
        $owned = $owned || (! $blocked && $visible
            && ($userId === $book->user_publisher_id || (! $book->requiresPurchase()
                && (! $book->isGold() || app(PremiumService::class)->isActive(\App\Support\CurrentInstall::id(), $userId)))));
        if (! $owned && ! $visible) {
            throw ApiException::notFound('BOOK_NOT_FOUND', 'Book not found');
        }
        $pdf = BookAsset::where('book_id', $bookId)->where('kind', 'PDF')->where('active', true)->first();
        $pdfAccess = $pdf === null ? ['available' => false]
            : ($owned ? Util::compact(['available' => true, 'sizeBytes' => $pdf->size_bytes, 'sha256' => $pdf->sha256, 'version' => $book->content_version])
                : ['available' => true]);
        $audioAccess = $book->audiobookAvailable()
            ? ['available' => true, 'trackCount' => $book->audio_track_count, 'durationMs' => $book->audio_total_duration_ms]
            : ['available' => false];
        $reason = $owned ? null : ($blocked ? 'ACCESS_BLOCKED' : ($book->requiresPurchase() ? 'PURCHASE_REQUIRED' : ($book->isGold() ? 'GOLD_ONLY' : 'NOT_AVAILABLE')));

        return Util::compact([
            'bookId' => $bookId,
            'owned' => $owned,
            'access' => $book->requiresPurchase() ? 'PAID' : ($book->isGold() ? 'GOLD' : 'FREE'),
            'canPurchase' => $book->requiresPurchase() && $visible && ! $owned && ! $blocked,
            'reason' => $reason,
            'pdf' => $pdfAccess,
            'audio' => $audioAccess,
        ]);
    }
}
