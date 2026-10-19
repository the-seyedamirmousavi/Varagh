package com.mid.varagh.server.commerce;

import com.mid.varagh.server.catalog.AssetKind;
import com.mid.varagh.server.catalog.Book;
import com.mid.varagh.server.catalog.BookAsset;
import com.mid.varagh.server.catalog.BookMapper;
import com.mid.varagh.server.catalog.CatalogDtos.PageResponse;
import com.mid.varagh.server.catalog.BookAssetRepository;
import com.mid.varagh.server.catalog.BookRepository;
import com.mid.varagh.server.commerce.CommerceDtos.AccessInfo;
import com.mid.varagh.server.commerce.CommerceDtos.FormatAccess;
import com.mid.varagh.server.commerce.CommerceDtos.PurchasedBook;
import com.mid.varagh.server.commerce.CommerceEnums.EntitlementStatus;
import com.mid.varagh.server.commerce.CommerceEnums.OrderStatus;
import com.mid.varagh.server.commerce.EntitlementRepository;
import com.mid.varagh.server.commerce.OrderRepository;
import com.mid.varagh.server.common.ApiException;
import org.springframework.data.domain.Page;
import org.springframework.data.domain.PageRequest;
import org.springframework.stereotype.Service;
import org.springframework.transaction.annotation.Transactional;

import java.util.Map;
import java.util.UUID;
import java.util.function.Function;
import java.util.stream.Collectors;

/** The reader's purchased books and the "what can I do with this book" check. */
@Service
@Transactional(readOnly = true)
public class LibraryAccessService {
    private final EntitlementRepository entitlements;
    private final OrderRepository orders;
    private final BookRepository books;
    private final BookAssetRepository assets;
    private final BookMapper mapper;

    public LibraryAccessService(EntitlementRepository entitlements, OrderRepository orders, BookRepository books,
                                BookAssetRepository assets, BookMapper mapper) {
        this.entitlements = entitlements;
        this.orders = orders;
        this.books = books;
        this.assets = assets;
        this.mapper = mapper;
    }

    /** Active entitlements with the data a client needs to download or refresh its local copy. */
    public PageResponse<PurchasedBook> purchases(UUID userId, int page, int size) {
        Page<Entitlement> rows = entitlements.findByUserIdAndStatusOrderByGrantedAtDesc(userId,
                EntitlementStatus.ACTIVE, PageRequest.of(Math.max(page, 0), Math.min(Math.max(size, 1), 100)));
        Map<UUID, Book> byId = books.findAllById(rows.map(Entitlement::getBookId).toList()).stream()
                .collect(Collectors.toMap(Book::getId, Function.identity()));
        return PageResponse.of(rows.map(e -> {
            Book b = byId.get(e.getBookId());
            BookAsset pdf = assets.findByBookIdAndKindAndActiveTrue(b.getId(), AssetKind.PDF).orElse(null);
            return new PurchasedBook(mapper.summary(b, true), e.getGrantedAt().toEpochMilli(), e.getSource(),
                    pdf == null ? null : pdf.getSizeBytes(), pdf == null ? null : pdf.getSha256(), b.getContentVersion());
        }));
    }

    /** Eligibility and format availability for one book; file details are revealed to owners only. */
    public AccessInfo access(UUID userId, UUID bookId) {
        Book book = books.findById(bookId).orElseThrow(() -> ApiException.notFound("BOOK_NOT_FOUND", "Book not found"));
        boolean owned = entitlements.existsByUserIdAndBookIdAndStatus(userId, bookId, EntitlementStatus.ACTIVE);
        if (!owned && !book.isPublishedInStore()) {
            throw ApiException.notFound("BOOK_NOT_FOUND", "Book not found");
        }
        BookAsset pdf = assets.findByBookIdAndKindAndActiveTrue(bookId, AssetKind.PDF).orElse(null);
        FormatAccess pdfAccess = pdf == null ? new FormatAccess(false, null, null, null, null, null)
                : owned ? new FormatAccess(true, pdf.getSizeBytes(), pdf.getSha256(), book.getContentVersion(), null, null)
                : new FormatAccess(true, null, null, null, null, null);
        FormatAccess audioAccess = book.isAudiobookAvailable()
                ? new FormatAccess(true, null, null, null, book.getAudioTrackCount(), book.getAudioTotalDurationMs())
                : new FormatAccess(false, null, null, null, null, null);
        boolean purchasable = book.isPublishedInStore() && (book.isHasPdf() || book.isAudiobookAvailable());
        String reason = owned ? "ALREADY_OWNED" : purchasable ? null : "NOT_PURCHASABLE";
        UUID pending = owned ? null : orders.findFirstByUserIdAndBookIdAndStatus(userId, bookId, OrderStatus.PENDING)
                .map(PurchaseOrder::getId).orElse(null);
        return new AccessInfo(bookId, owned, !owned && purchasable, reason, mapper.price(book), pending, pdfAccess,
                audioAccess);
    }
}
