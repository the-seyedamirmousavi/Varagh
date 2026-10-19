package com.mid.varagh.server.commerce;

import com.mid.varagh.server.audit.AuditService;
import com.mid.varagh.server.catalog.Book;
import com.mid.varagh.server.catalog.CatalogDtos.Money;
import com.mid.varagh.server.catalog.CatalogDtos.PageResponse;
import com.mid.varagh.server.catalog.BookRepository;
import com.mid.varagh.server.catalog.CatalogService;
import com.mid.varagh.server.commerce.CommerceDtos.OrderView;
import com.mid.varagh.server.commerce.CommerceDtos.PaymentSummary;
import com.mid.varagh.server.commerce.CommerceEnums.EntitlementSource;
import com.mid.varagh.server.commerce.CommerceEnums.OrderStatus;
import com.mid.varagh.server.commerce.OrderRepository;
import com.mid.varagh.server.commerce.PaymentTransactionRepository;
import com.mid.varagh.server.common.ApiException;
import com.mid.varagh.server.config.VaraghProperties;
import org.slf4j.Logger;
import org.slf4j.LoggerFactory;
import org.springframework.dao.DataIntegrityViolationException;
import org.springframework.data.domain.PageRequest;
import org.springframework.scheduling.annotation.Scheduled;
import org.springframework.stereotype.Service;
import org.springframework.transaction.annotation.Transactional;

import java.time.Clock;
import java.time.Instant;
import java.util.List;
import java.util.Optional;
import java.util.UUID;

@Service
public class OrderService {
    private static final Logger log = LoggerFactory.getLogger(OrderService.class);

    private final OrderRepository orders;
    private final PaymentTransactionRepository transactions;
    private final BookRepository books;
    private final CatalogService catalog;
    private final EntitlementService entitlements;
    private final AuditService audit;
    private final VaraghProperties props;
    private final Clock clock;

    public OrderService(OrderRepository orders, PaymentTransactionRepository transactions, BookRepository books,
                        CatalogService catalog, EntitlementService entitlements, AuditService audit,
                        VaraghProperties props, Clock clock) {
        this.orders = orders;
        this.transactions = transactions;
        this.books = books;
        this.catalog = catalog;
        this.entitlements = entitlements;
        this.audit = audit;
        this.props = props;
        this.clock = clock;
    }

    /**
     * Creates (or returns) the pending order for this reader and book. The price is read from the
     * catalog here, on the server; the client sends only the book id.
     */
    @Transactional
    public OrderView create(UUID userId, UUID bookId, String idempotencyKey) {
        String key = normalizeKey(idempotencyKey);
        if (key != null) {
            Optional<PurchaseOrder> replay = orders.findByUserIdAndIdempotencyKey(userId, key);
            if (replay.isPresent()) {
                if (!replay.get().getBookId().equals(bookId)) {
                    throw ApiException.conflict("IDEMPOTENCY_KEY_REUSED", "This Idempotency-Key was used for another book");
                }
                return view(replay.get());
            }
        }
        Book book = catalog.visibleBook(bookId);
        if (!book.isHasPdf() && !book.isAudiobookAvailable()) {
            throw ApiException.conflict("NOT_PURCHASABLE", "This book is not available for purchase yet");
        }
        if (entitlements.hasAccess(userId, bookId)) {
            throw ApiException.conflict("ALREADY_OWNED", "You already own this book");
        }
        Instant now = Instant.now(clock);

        Optional<PurchaseOrder> open = orders.findFirstByUserIdAndBookIdAndStatus(userId, bookId, OrderStatus.PENDING);
        if (open.isPresent()) {
            PurchaseOrder existing = open.get();
            boolean stale = !existing.getExpiresAt().isAfter(now)
                    || existing.getAmount() != book.getPriceAmount()
                    || !existing.getCurrency().equals(book.getPriceCurrency());
            if (!stale) {
                return view(existing);
            }
            // The price changed (or the order timed out): the old order must not be payable at the old price.
            closeUnpaid(existing, stale && existing.getExpiresAt().isAfter(now) ? OrderStatus.CANCELLED : OrderStatus.EXPIRED);
            orders.flush();
        }

        PurchaseOrder order = new PurchaseOrder();
        order.setUserId(userId);
        order.setBookId(bookId);
        order.setAmount(book.getPriceAmount());
        order.setCurrency(book.getPriceCurrency());
        order.setIdempotencyKey(key);
        order.setCreatedAt(now);
        order.setUpdatedAt(now);
        order.setExpiresAt(now.plus(props.store().orderTtl()));
        try {
            orders.saveAndFlush(order);
        } catch (DataIntegrityViolationException e) {
            // A concurrent request created the open order first: return that one.
            throw ApiException.conflict("ORDER_CONFLICT", "Another purchase of this book is in progress, retry");
        }
        audit.user(userId, "ORDER_CREATED", "Order", order.getId(),
                "book=" + bookId + " amount=" + order.getAmount() + " " + order.getCurrency());

        if (order.getAmount() == 0) {
            order.setStatus(OrderStatus.PAID);
            order.setPaidAt(now);
            orders.save(order);
            entitlements.grant(userId, bookId, order.getId(), EntitlementSource.FREE);
            audit.user(userId, "ORDER_PAID_FREE", "Order", order.getId(), null);
        }
        return view(order);
    }

    @Transactional(readOnly = true)
    public OrderView get(UUID userId, UUID orderId) {
        return view(owned(userId, orderId));
    }

    @Transactional(readOnly = true)
    public PageResponse<OrderView> list(UUID userId, int page, int size) {
        return PageResponse.of(orders.findByUserIdOrderByCreatedAtDesc(userId,
                PageRequest.of(Math.max(page, 0), Math.min(Math.max(size, 1), 50))).map(this::view));
    }

    @Transactional
    public OrderView cancel(UUID userId, UUID orderId) {
        PurchaseOrder order = orders.findByIdForUpdate(orderId).filter(o -> o.getUserId().equals(userId))
                .orElseThrow(() -> ApiException.notFound("ORDER_NOT_FOUND", "Order not found"));
        if (order.getStatus() == OrderStatus.CANCELLED) {
            return view(order);
        }
        if (order.getStatus() != OrderStatus.PENDING) {
            throw ApiException.conflict("ORDER_NOT_CANCELLABLE", "This order can no longer be cancelled");
        }
        closeUnpaid(order, OrderStatus.CANCELLED);
        audit.user(userId, "ORDER_CANCELLED", "Order", order.getId(), null);
        return view(order);
    }

    /**
     * Stops an unpaid order. Its open payment attempts are deliberately left INITIATED: a payment
     * already in flight at the gateway is still honoured if its verification succeeds, because
     * money must never be taken for nothing.
     */
    void closeUnpaid(PurchaseOrder order, OrderStatus status) {
        order.setStatus(status);
        order.setUpdatedAt(Instant.now(clock));
        orders.save(order);
    }

    /** Orders left unpaid past their deadline stop being "open", freeing the reader to start a fresh one. */
    @Scheduled(fixedDelay = 60_000)
    @Transactional
    public void expireStale() {
        List<PurchaseOrder> stale = orders.findExpired(Instant.now(clock));
        for (PurchaseOrder order : stale) {
            order.setStatus(OrderStatus.EXPIRED);
            order.setUpdatedAt(Instant.now(clock));
            orders.save(order);
        }
        if (!stale.isEmpty()) {
            log.info("Expired {} unpaid orders", stale.size());
        }
    }

    PurchaseOrder owned(UUID userId, UUID orderId) {
        // Another reader's order is reported as missing, not forbidden: ids reveal nothing.
        return orders.findByIdAndUserId(orderId, userId)
                .orElseThrow(() -> ApiException.notFound("ORDER_NOT_FOUND", "Order not found"));
    }

    public OrderView view(PurchaseOrder o) {
        String title = books.findById(o.getBookId()).map(Book::getTitle).orElse(null);
        PaymentSummary payment = transactions.findByOrderIdOrderByCreatedAtAsc(o.getId()).stream()
                .reduce((first, second) -> second)
                .map(t -> new PaymentSummary(t.getId(), t.getProvider(), t.getStatus())).orElse(null);
        boolean granted = o.getStatus() == OrderStatus.PAID
                && entitlements.hasAccess(o.getUserId(), o.getBookId());
        return new OrderView(o.getId(), o.getBookId(), title, new Money(o.getAmount(), o.getCurrency()), o.getStatus(),
                o.getCreatedAt().toEpochMilli(), o.getPaidAt() == null ? null : o.getPaidAt().toEpochMilli(),
                o.getExpiresAt().toEpochMilli(), granted, payment);
    }

    private static String normalizeKey(String key) {
        if (key == null || key.isBlank()) {
            return null;
        }
        String trimmed = key.trim();
        if (trimmed.length() > 80) {
            throw ApiException.invalid("INVALID_IDEMPOTENCY_KEY", "Idempotency-Key is at most 80 characters");
        }
        return trimmed;
    }
}
