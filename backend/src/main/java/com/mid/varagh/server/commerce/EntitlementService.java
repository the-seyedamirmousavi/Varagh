package com.mid.varagh.server.commerce;

import com.mid.varagh.server.audit.AuditService;
import com.mid.varagh.server.catalog.Book;
import com.mid.varagh.server.catalog.BookRepository;
import com.mid.varagh.server.commerce.CommerceEnums.EntitlementSource;
import com.mid.varagh.server.commerce.CommerceEnums.EntitlementStatus;
import com.mid.varagh.server.commerce.EntitlementRepository;
import com.mid.varagh.server.common.ApiException;
import com.mid.varagh.server.config.VaraghProperties;
import org.springframework.stereotype.Service;
import org.springframework.transaction.annotation.Transactional;

import java.time.Clock;
import java.time.Instant;
import java.util.List;
import java.util.Optional;
import java.util.UUID;

/**
 * Access policy (also in docs/access-policy.md):
 * <ul>
 *   <li>A verified purchase (or a zero-price claim, or an admin grant) creates an ACTIVE entitlement
 *       to the whole book: its PDF and its audiobook, if any.</li>
 *   <li>Entitlements survive logout, reinstall and new devices; they live only on the server.</li>
 *   <li>They also survive the book being unpublished or archived: a buyer keeps what they bought.</li>
 *   <li>A refund or dispute REVOKES the entitlement immediately; the next library refresh makes the
 *       app delete its local copy. A later successful purchase re-activates the same row.</li>
 *   <li>Admins can grant and revoke manually; every change is audited.</li>
 * </ul>
 */
@Service
public class EntitlementService {
    private final EntitlementRepository entitlements;
    private final BookRepository books;
    private final AuditService audit;
    private final Clock clock;
    private final VaraghProperties props;

    public EntitlementService(EntitlementRepository entitlements, BookRepository books, AuditService audit,
                              Clock clock, VaraghProperties props) {
        this.props = props;
        this.entitlements = entitlements;
        this.books = books;
        this.audit = audit;
        this.clock = clock;
    }

    @Transactional(readOnly = true)
    public boolean hasAccess(UUID userId, UUID bookId) {
        return entitlements.existsByUserIdAndBookIdAndStatus(userId, bookId, EntitlementStatus.ACTIVE);
    }

    /**
     * The gate in front of every content and audio endpoint. Strangers get 404 for books they cannot
     * see at all (drafts) and 403 NOT_ENTITLED for visible books they have not bought.
     */
    @Transactional(readOnly = true)
    public Book requireAccess(UUID userId, UUID bookId) {
        Book book = books.findById(bookId).orElseThrow(() -> ApiException.notFound("BOOK_NOT_FOUND", "Book not found"));
        if (hasAccess(userId, bookId)) {
            return book;
        }
        if (!book.isPublishedInStore()) {
            throw ApiException.notFound("BOOK_NOT_FOUND", "Book not found");
        }
        throw ApiException.forbidden("NOT_ENTITLED", "Purchase this book to access it");
    }

    /**
     * Like [requireAccess] but for endpoints that may be called without signing in: a published book
     * with price 0 is open to everybody while {@code varagh.auth.login-required} is off. Everything
     * else still needs an account, and anonymous callers get 401 (not 403) so the app knows to sign in.
     */
    @Transactional(readOnly = true)
    public Book requireAccessOrFree(Optional<UUID> userId, UUID bookId) {
        Book book = books.findById(bookId).orElseThrow(() -> ApiException.notFound("BOOK_NOT_FOUND", "Book not found"));
        if (userId.isPresent() && hasAccess(userId.get(), bookId)) {
            return book;
        }
        if (!book.isPublishedInStore()) {
            throw ApiException.notFound("BOOK_NOT_FOUND", "Book not found");
        }
        if (book.getPriceAmount() == 0 && (userId.isPresent() || !props.auth().loginRequired())) {
            return book;
        }
        if (userId.isEmpty()) {
            throw ApiException.unauthorized("UNAUTHORIZED", "Sign in to access this book");
        }
        throw ApiException.forbidden("NOT_ENTITLED", "Purchase this book to access it");
    }

    /** Idempotent: an existing ACTIVE entitlement is returned unchanged; a REVOKED one is re-activated. */
    @Transactional
    public Entitlement grant(UUID userId, UUID bookId, UUID orderId, EntitlementSource source) {
        Instant now = Instant.now(clock);
        Entitlement existing = entitlements.findByUserIdAndBookId(userId, bookId).orElse(null);
        if (existing != null) {
            if (existing.isActive()) {
                return existing;
            }
            existing.setStatus(EntitlementStatus.ACTIVE);
            existing.setSource(source);
            existing.setOrderId(orderId);
            existing.setGrantedAt(now);
            existing.setRevokedAt(null);
            existing.setRevokeReason(null);
            audit.system("ENTITLEMENT_REACTIVATED", "Entitlement", existing.getId(), "user=" + userId + " book=" + bookId);
            return entitlements.save(existing);
        }
        Entitlement e = new Entitlement();
        e.setUserId(userId);
        e.setBookId(bookId);
        e.setOrderId(orderId);
        e.setSource(source);
        e.setStatus(EntitlementStatus.ACTIVE);
        e.setGrantedAt(now);
        entitlements.save(e);
        audit.system("ENTITLEMENT_GRANTED", "Entitlement", e.getId(),
                "user=" + userId + " book=" + bookId + " source=" + source);
        return e;
    }

    @Transactional
    public void revoke(UUID userId, UUID bookId, String reason) {
        entitlements.findByUserIdAndBookId(userId, bookId).ifPresent(e -> revoke(e, reason));
    }

    /** Revokes whatever the given order granted (used by refunds and disputes). */
    @Transactional
    public void revokeForOrder(UUID orderId, String reason) {
        entitlements.findByOrderId(orderId).forEach(e -> revoke(e, reason));
    }

    private void revoke(Entitlement e, String reason) {
        if (!e.isActive()) {
            return;
        }
        e.setStatus(EntitlementStatus.REVOKED);
        e.setRevokedAt(Instant.now(clock));
        e.setRevokeReason(reason == null ? null : reason.substring(0, Math.min(reason.length(), 200)));
        entitlements.save(e);
        audit.system("ENTITLEMENT_REVOKED", "Entitlement", e.getId(), "user=" + e.getUserId() + " book=" + e.getBookId());
    }

    @Transactional(readOnly = true)
    public List<Entitlement> forOrder(UUID orderId) {
        return entitlements.findByOrderId(orderId);
    }
}
