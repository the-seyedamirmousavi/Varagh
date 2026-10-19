<?php

namespace App\Services\Media;

use App\Models\Book;
use App\Models\BookAsset;
use App\Services\Commerce\EntitlementService;
use App\Services\Storage\StorageService;
use App\Support\ApiException;
use Illuminate\Support\Str;

class ContentService
{
    public function __construct(
        private readonly EntitlementService $access,
        private readonly StorageService $storage,
    ) {
    }

    /**
     * The PDF of a book the caller owns (or of a free book while login is optional). Same entitlement
     * gate as audio.
     *
     * @return array{path: string, contentType: string, sizeBytes: int, sha256: string, version: int}
     */
    public function pdf(?string $userId, string $bookId): array
    {
        $book = $this->access->requireAccessOrFree($userId, $bookId);
        $asset = BookAsset::where('book_id', $book->id)->where('kind', 'PDF')->where('active', true)->first()
            ?? throw ApiException::notFound('CONTENT_NOT_AVAILABLE', 'This book has no readable edition');

        return $this->info($asset, $book->content_version);
    }

    /** Covers are public for books visible in the store, and 404 for everything else. */
    public function cover(string $bookId): array
    {
        $book = Str::isUuid($bookId) ? Book::find($bookId) : null;
        if ($book === null || ! $book->isPublishedInStore()) {
            throw ApiException::notFound('NOT_FOUND', 'Not found');
        }

        return $this->coverOf($book);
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

    private function info(BookAsset $asset, int $version): array
    {
        return [
            'path' => $this->storage->path($asset->storage_key),
            'contentType' => $asset->content_type,
            'sizeBytes' => (int) $asset->size_bytes,
            'sha256' => $asset->sha256,
            'version' => $version,
        ];
    }
}
