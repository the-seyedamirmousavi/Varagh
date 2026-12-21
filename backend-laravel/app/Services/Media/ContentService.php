<?php

namespace App\Services\Media;

use App\Models\Book;
use App\Models\BookAsset;
use App\Models\BookEdition;
use App\Models\BookPoster;
use App\Services\Catalog\CatalogService;
use App\Services\Catalog\PreparationAvailability;
use App\Services\Commerce\EntitlementService;
use App\Services\Commerce\PremiumService;
use App\Services\Storage\StorageService;
use App\Support\ApiException;
use App\Support\Languages;
use Illuminate\Support\Str;

class ContentService
{
    public function __construct(
        private readonly EntitlementService $access,
        private readonly StorageService $storage,
        private readonly PreparationAvailability $availability,
    ) {
    }

    /**
     * The PDF of a book the caller owns (or of a free book while login is optional). Same entitlement
     * gate as audio. [$language] picks an edition in another language; owning the book gives all of them.
     * Without it (or with the book's own language) it is the original edition.
     *
     * @return array{path: string, contentType: string, sizeBytes: int, sha256: string, version: int}
     */
    public function pdf(?string $userId, string $bookId, ?string $language = null): array
    {
        $book = Str::isUuid($bookId) ? Book::find($bookId) : null;
        if ($book === null) {
            throw ApiException::notFound('BOOK_NOT_FOUND', 'Book not found');
        }
        $asked = $language === null ? '' : trim($language);
        $code = $asked === '' ? null : Languages::normalize($asked);
        if ($asked !== '' && $code === null) {
            throw ApiException::notFound('EDITION_NOT_FOUND', 'This book has no edition in that language');
        }
        $language = $code ?? $book->language;
        $goldOnlyUntil = $this->availability->goldOnlyUntil($book, $this->availability->goldWindows($book), $language);
        $completed = $book->isPublishedInStore() && $goldOnlyUntil !== null;
        if (! $completed) {
            $book = $this->access->requireAccessOrFree($userId, $bookId);
        } elseif ($userId !== null && $this->access->isBlocked($userId, $bookId)) {
            throw ApiException::forbidden('ACCESS_BLOCKED', 'Access to this book has been closed for your account');
        } elseif ($userId === null && config('varagh.auth.login_required')) {
            throw ApiException::unauthorized('UNAUTHORIZED', 'Sign in to access this book');
        }
        $gold = $goldOnlyUntil !== null && $userId !== null && app(PremiumService::class)->isActive(\App\Support\CurrentInstall::id(), $userId);
        $this->availability->assertDownloadable($book, $language, $goldOnlyUntil, $gold);
        if ($code !== null && $code !== $book->language) {
            $edition = BookEdition::where('book_id', $book->id)->where('language', $code)->whereNotNull('storage_key')->first()
                ?? throw ApiException::notFound('EDITION_NOT_FOUND', 'This book has no edition in that language');

            return [
                'path' => $this->publishedPdfPath($book, $code, $edition->sha256, $edition->storage_key),
                'contentType' => $edition->content_type,
                'sizeBytes' => (int) $edition->size_bytes,
                'sha256' => $edition->sha256,
                'version' => (int) $edition->version,
            ];
        }
        $asset = BookAsset::where('book_id', $book->id)->where('kind', 'PDF')->where('active', true)->first()
            ?? throw ApiException::notFound('CONTENT_NOT_AVAILABLE', 'This book has no readable edition');

        $info = $this->info($asset, $book->content_version, $this->publishedPdfPath(
            $book, Languages::normalize($book->language), $asset->sha256, $asset->storage_key,
        ));

        return $info;
    }

    private function publishedPdfPath(Book $book, ?string $language, string $sha256, string $fallback): string
    {
        $edition = (int) $book->edition_number;
        if ($edition > 0 && $language !== null && preg_match('/^[a-f0-9]{64}$/D', $sha256)) {
            $key = "studio-files/{$book->id}/$edition/$language/book.pdf/$sha256";
            if (\Illuminate\Support\Facades\Storage::disk('local')->fileExists($key)) {
                return $this->storage->path($key);
            }
        }

        return $this->storage->path($fallback);
    }

    /** Covers are public for books visible in the store, and 404 for everything else. */
    public function cover(string $bookId, ?string $language = null, ?string $viewer = null): array
    {
        $book = Str::isUuid($bookId) ? Book::find($bookId) : null;
        if ($book === null || (! $book->isPublishedInStore() && ! CatalogService::canPreviewBook($book, $viewer))) {
            throw ApiException::notFound('NOT_FOUND', 'Not found');
        }

        if ($language !== null) {
            $code = Languages::normalize($language);
            foreach (array_unique(array_filter([$code, 'fa'])) as $candidate) {
                if ($candidate === $book->language) {
                    break;
                }
                $edition = BookEdition::where('book_id', $book->id)->where('language', $candidate)->first();
                if ($edition?->cover_storage_key !== null) {
                    return [
                        'private' => ! $book->isPublishedInStore(),
                        'path' => $this->storage->path($edition->cover_storage_key),
                        'contentType' => $edition->cover_content_type,
                        'sha256' => $edition->cover_sha256,
                    ];
                }
            }
        }

        return $this->coverOf($book) + ['private' => ! $book->isPublishedInStore()];
    }

    /** A banner poster: public for books visible in the store; [$forAdmin] also for drafts. */
    public function poster(string $bookId, string $language, bool $forAdmin = false, ?string $viewer = null): array
    {
        $book = Str::isUuid($bookId) ? Book::find($bookId) : null;
        if ($book === null || (! $forAdmin && ! $book->isPublishedInStore() && ! CatalogService::canPreviewBook($book, $viewer))) {
            throw ApiException::notFound('NOT_FOUND', 'Not found');
        }
        $poster = BookPoster::where('book_id', $book->id)->where('language', (string) Languages::normalize($language))->first()
            ?? throw ApiException::notFound('NOT_FOUND', 'Not found');

        return [
            'private' => ! $book->isPublishedInStore(),
            'path' => $this->storage->path($poster->storage_key), 'contentType' => $poster->content_type,
            'sizeBytes' => (int) $poster->size_bytes, 'sha256' => $poster->sha256, 'version' => (int) $poster->version,
        ];
    }

    /** Admin preview of any book's cover, including drafts. */
    public function coverForAdmin(string $bookId): array
    {
        $book = Str::isUuid($bookId) ? Book::find($bookId) : null;

        return $this->coverOf($book ?? throw ApiException::notFound('BOOK_NOT_FOUND', 'Book not found'));
    }

    private function coverOf(Book $book): array
    {
        $asset = BookAsset::where('book_id', $book->id)->where('kind', 'COVER')->where('active', true)->first()
            ?? throw ApiException::notFound('NOT_FOUND', 'Not found');

        return $this->info($asset, $asset->version);
    }

    private function info(BookAsset $asset, int $version, ?string $path = null): array
    {
        return [
            'path' => $path ?? $this->storage->path($asset->storage_key),
            'contentType' => $asset->content_type,
            'sizeBytes' => (int) $asset->size_bytes,
            'sha256' => $asset->sha256,
            'version' => $version,
        ];
    }
}
