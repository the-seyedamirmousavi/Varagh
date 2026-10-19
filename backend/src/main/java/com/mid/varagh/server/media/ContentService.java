package com.mid.varagh.server.media;

import com.mid.varagh.server.catalog.AssetKind;
import com.mid.varagh.server.catalog.Book;
import com.mid.varagh.server.catalog.BookAsset;
import com.mid.varagh.server.catalog.BookAssetRepository;
import com.mid.varagh.server.catalog.BookRepository;
import com.mid.varagh.server.commerce.EntitlementService;
import com.mid.varagh.server.common.ApiException;
import org.springframework.core.io.Resource;
import org.springframework.stereotype.Service;
import org.springframework.transaction.annotation.Transactional;

import java.util.UUID;

/** Delivery of the readable edition (PDF) and of public covers. */
@Service
@Transactional(readOnly = true)
public class ContentService {
    private final EntitlementService access;
    private final BookRepository books;
    private final BookAssetRepository assets;
    private final StorageService storage;

    public ContentService(EntitlementService access, BookRepository books, BookAssetRepository assets,
                          StorageService storage) {
        this.access = access;
        this.books = books;
        this.assets = assets;
        this.storage = storage;
    }

    public record FileInfo(Resource resource, String contentType, long sizeBytes, String sha256, int version) {
    }

    /** The PDF of a book the caller owns. Same entitlement gate as audio. */
    public FileInfo pdf(UUID userId, UUID bookId) {
        return pdf(java.util.Optional.of(userId), bookId);
    }

    /** Same, for callers that may be anonymous: free books are open unless login is required. */
    public FileInfo pdf(java.util.Optional<UUID> userId, UUID bookId) {
        Book book = access.requireAccessOrFree(userId, bookId);
        BookAsset asset = assets.findByBookIdAndKindAndActiveTrue(book.getId(), AssetKind.PDF)
                .orElseThrow(() -> ApiException.notFound("CONTENT_NOT_AVAILABLE", "This book has no readable edition"));
        return info(asset);
    }

    /** Covers are public for books visible in the store, and 404 for everything else. */
    public FileInfo cover(UUID bookId) {
        Book book = books.findById(bookId).filter(Book::isPublishedInStore)
                .orElseThrow(() -> ApiException.notFound("NOT_FOUND", "Not found"));
        return coverOf(book);
    }

    /** Admin preview of any book's cover, including drafts. */
    public FileInfo coverForAdmin(UUID bookId) {
        return coverOf(books.findById(bookId).orElseThrow(() -> ApiException.notFound("BOOK_NOT_FOUND", "Book not found")));
    }

    private FileInfo coverOf(Book book) {
        BookAsset asset = assets.findByBookIdAndKindAndActiveTrue(book.getId(), AssetKind.COVER)
                .orElseThrow(() -> ApiException.notFound("NOT_FOUND", "Not found"));
        return info(asset);
    }

    private FileInfo info(BookAsset asset) {
        return new FileInfo(storage.load(asset.getStorageKey()), asset.getContentType(), asset.getSizeBytes(),
                asset.getSha256(), asset.getVersion());
    }
}
