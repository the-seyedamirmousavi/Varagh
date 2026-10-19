package com.mid.varagh.server.commerce.payment;

import com.mid.varagh.server.audit.AuditService;
import com.mid.varagh.server.catalog.Book;
import com.mid.varagh.server.catalog.BookRepository;
import com.mid.varagh.server.commerce.CommerceDtos.PaymentInitiation;
import com.mid.varagh.server.commerce.CommerceEnums.EntitlementSource;
import com.mid.varagh.server.commerce.CommerceEnums.OrderStatus;
import com.mid.varagh.server.commerce.CommerceEnums.PaymentStatus;
import com.mid.varagh.server.commerce.OrderRepository;
import com.mid.varagh.server.commerce.PaymentTransactionRepository;
import com.mid.varagh.server.commerce.EntitlementService;
import com.mid.varagh.server.commerce.PaymentTransaction;
import com.mid.varagh.server.commerce.PurchaseOrder;
import com.mid.varagh.server.commerce.payment.PaymentProvider.InitiateRequest;
import com.mid.varagh.server.commerce.payment.PaymentProvider.Initiated;
import com.mid.varagh.server.commerce.payment.PaymentProvider.Outcome;
import com.mid.varagh.server.commerce.payment.PaymentProvider.Verification;
import com.mid.varagh.server.commerce.payment.PaymentProvider.VerifyRequest;
import com.mid.varagh.server.commerce.payment.PaymentProvider.WebhookEvent;
import com.mid.varagh.server.common.ApiException;
import com.mid.varagh.server.config.PublicUrls;
import com.mid.varagh.server.config.VaraghProperties;
import org.slf4j.Logger;
import org.slf4j.LoggerFactory;
import org.springframework.data.domain.PageRequest;
import org.springframework.http.HttpStatus;
import org.springframework.scheduling.annotation.Scheduled;
import org.springframework.stereotype.Service;
import org.springframework.transaction.PlatformTransactionManager;
import org.springframework.transaction.support.TransactionTemplate;

import java.time.Clock;
import java.time.Duration;
import java.time.Instant;
import java.util.List;
import java.util.Locale;
import java.util.Map;
import java.util.UUID;

/**
 * The purchase state machine.
 *
 * Rules that keep it safe:
 * <ul>
 *   <li>Only a gateway verification (server-to-server) or a signed webhook changes money state.
 *       No endpoint accepts "the app says it paid".</li>
 *   <li>Settlement is idempotent: the transaction row is locked, and only an INITIATED transaction can
 *       settle, so repeated or concurrent callbacks produce one payment, one PAID order, one entitlement.</li>
 *   <li>The amount verified at the gateway is the amount stored on our transaction, which was copied
 *       from the order's server-side price snapshot; the client never supplies an amount.</li>
 *   <li>A verified payment is honoured even if the order expired meanwhile: customers are never charged for nothing.
 *       A second verified payment for an already paid order is recorded and flagged for refund.</li>
 *   <li>Locks are always taken transaction-row first, order second.</li>
 * </ul>
 */
@Service
public class PaymentService {
    private static final Logger log = LoggerFactory.getLogger(PaymentService.class);
    /** An open gateway session older than this is not reused; a fresh one is created. */
    private static final Duration GATEWAY_SESSION = Duration.ofMinutes(15);

    public enum CallbackStatus {PAID, CANCELLED, FAILED, PENDING, UNKNOWN}

    public record CallbackResult(UUID orderId, CallbackStatus status) {
    }

    private final PaymentProviders providers;
    private final OrderRepository orders;
    private final PaymentTransactionRepository transactions;
    private final BookRepository books;
    private final EntitlementService entitlements;
    private final AuditService audit;
    private final PublicUrls urls;
    private final VaraghProperties props;
    private final Clock clock;
    private final TransactionTemplate tx;

    public PaymentService(PaymentProviders providers, OrderRepository orders,
                          PaymentTransactionRepository transactions, BookRepository books,
                          EntitlementService entitlements, AuditService audit, PublicUrls urls,
                          VaraghProperties props, Clock clock, PlatformTransactionManager txManager) {
        this.providers = providers;
        this.orders = orders;
        this.transactions = transactions;
        this.books = books;
        this.entitlements = entitlements;
        this.audit = audit;
        this.urls = urls;
        this.props = props;
        this.clock = clock;
        this.tx = new TransactionTemplate(txManager);
    }

    public List<String> enabledProviders() {
        return providers.enabledIds();
    }

    // ------------------------------------------------------------------ initiate

    private record Prepared(UUID orderId, long amount, String currency, String title, PaymentTransaction existing,
                            boolean expired) {
    }

    public PaymentInitiation initiate(UUID userId, UUID orderId, String providerId) {
        PaymentProvider provider = providers.require(providerId);
        Prepared prepared = tx.execute(status -> {
            PurchaseOrder order = orders.findByIdAndUserId(orderId, userId)
                    .orElseThrow(() -> ApiException.notFound("ORDER_NOT_FOUND", "Order not found"));
            if (order.getStatus() == OrderStatus.PAID) {
                throw ApiException.conflict("ALREADY_PAID", "This order is already paid");
            }
            if (order.getStatus() != OrderStatus.PENDING) {
                throw ApiException.conflict("ORDER_NOT_PAYABLE", "This order can no longer be paid; start a new purchase");
            }
            if (!order.getExpiresAt().isAfter(Instant.now(clock))) {
                return new Prepared(orderId, 0, null, null, null, true);
            }
            if (!provider.supportsCurrency(order.getCurrency())) {
                throw ApiException.invalid("CURRENCY_NOT_SUPPORTED",
                        "This payment method does not support " + order.getCurrency());
            }
            PaymentTransaction existing = transactions
                    .findFirstByOrderIdAndProviderAndStatusOrderByCreatedAtDesc(orderId, provider.id(), PaymentStatus.INITIATED)
                    .filter(t -> t.getCreatedAt().isAfter(Instant.now(clock).minus(GATEWAY_SESSION)))
                    .orElse(null);
            String title = books.findById(order.getBookId()).map(Book::getTitle).orElse("Varagh");
            return new Prepared(orderId, order.getAmount(), order.getCurrency(), title, existing, false);
        });
        if (prepared.expired()) {
            tx.executeWithoutResult(s -> orders.findByIdForUpdate(orderId).ifPresent(o -> {
                if (o.getStatus() == OrderStatus.PENDING) {
                    o.setStatus(OrderStatus.EXPIRED);
                    o.setUpdatedAt(Instant.now(clock));
                    orders.save(o);
                }
            }));
            throw ApiException.conflict("ORDER_EXPIRED", "This order expired; start a new purchase");
        }
        if (prepared.existing() != null) { // same attempt reopened: reuse the gateway session
            PaymentTransaction t = prepared.existing();
            return new PaymentInitiation(orderId, t.getId(), provider.id(), provider.paymentUrl(t.getProviderReference()));
        }

        PaymentTransaction attempt = new PaymentTransaction();
        String callback = urls.api("/payments/callback/" + provider.id().toLowerCase(Locale.ROOT));
        Initiated initiated;
        try { // the network call happens outside any database transaction
            initiated = provider.initiate(new InitiateRequest(orderId, attempt.getId(), prepared.amount(),
                    prepared.currency(), prepared.title(), callback));
        } catch (PaymentProvider.ProviderException e) {
            log.warn("Payment provider {} could not start a payment: {}", provider.id(), e.getMessage());
            throw new ApiException(HttpStatus.BAD_GATEWAY, "PAYMENT_PROVIDER_ERROR",
                    "The payment gateway is unavailable, try again shortly");
        }
        Instant now = Instant.now(clock);
        attempt.setOrderId(orderId);
        attempt.setProvider(provider.id());
        attempt.setStatus(PaymentStatus.INITIATED);
        attempt.setProviderReference(initiated.reference());
        attempt.setAmount(prepared.amount());
        attempt.setCurrency(prepared.currency());
        attempt.setCreatedAt(now);
        attempt.setUpdatedAt(now);
        tx.executeWithoutResult(s -> {
            transactions.saveAndFlush(attempt);
            audit.user(userId, "PAYMENT_INITIATED", "PaymentTransaction", attempt.getId(),
                    "order=" + orderId + " provider=" + provider.id());
        });
        return new PaymentInitiation(orderId, attempt.getId(), provider.id(), initiated.paymentUrl());
    }

    // ------------------------------------------------------------------ browser callback

    /** The gateway sent the user's browser back. The parameters only identify the attempt. */
    public CallbackResult handleCallback(String providerId, Map<String, String> params) {
        PaymentProvider provider = providers.forCallback(providerId);
        String reference = provider.extractReference(params).orElse(null);
        if (reference == null) {
            return new CallbackResult(null, CallbackStatus.UNKNOWN);
        }
        return tx.execute(s -> settle(provider, reference, params, true));
    }

    private CallbackResult settle(PaymentProvider provider, String reference, Map<String, String> params,
                                  boolean interactive) {
        PaymentTransaction t = transactions.findByProviderAndReferenceForUpdate(provider.id(), reference).orElse(null);
        if (t == null) {
            return new CallbackResult(null, CallbackStatus.UNKNOWN);
        }
        PurchaseOrder order = orders.findByIdForUpdate(t.getOrderId()).orElseThrow();
        if (t.getStatus() != PaymentStatus.INITIATED) { // replay: report the settled state, change nothing
            return new CallbackResult(order.getId(), statusOf(t, order));
        }
        Instant now = Instant.now(clock);
        if (interactive && provider.isCancelled(params)) {
            t.setStatus(PaymentStatus.CANCELLED);
            t.setUpdatedAt(now);
            transactions.save(t);
            audit.system("PAYMENT_CANCELLED", "PaymentTransaction", t.getId(), "order=" + order.getId());
            return new CallbackResult(order.getId(), CallbackStatus.CANCELLED);
        }

        Verification v = provider.verify(new VerifyRequest(reference, t.getAmount(), t.getCurrency()));
        switch (v.outcome()) {
            case PENDING:
                return new CallbackResult(order.getId(), CallbackStatus.PENDING);
            case FAILED:
                if (!interactive && now.isBefore(t.getCreatedAt().plus(props.store().orderTtl()).plus(Duration.ofMinutes(10)))) {
                    return new CallbackResult(order.getId(), CallbackStatus.PENDING); // may still be paid
                }
                t.setStatus(PaymentStatus.FAILED);
                t.setFailureReason(truncate(v.failureReason()));
                t.setUpdatedAt(now);
                transactions.save(t);
                audit.system("PAYMENT_FAILED", "PaymentTransaction", t.getId(),
                        "order=" + order.getId() + " reason=" + truncate(v.failureReason()));
                return new CallbackResult(order.getId(), CallbackStatus.FAILED);
            default:
                break;
        }

        // ---- verified by the gateway ----
        if (transactions.existsByProviderAndProviderPaymentId(provider.id(), v.providerPaymentId())) {
            t.setStatus(PaymentStatus.FAILED);
            t.setFailureReason("Gateway payment id already used");
            t.setUpdatedAt(now);
            transactions.save(t);
            audit.system("PAYMENT_REPLAY_REJECTED", "PaymentTransaction", t.getId(), "order=" + order.getId());
            return new CallbackResult(order.getId(), CallbackStatus.FAILED);
        }
        t.setStatus(PaymentStatus.SUCCEEDED);
        t.setProviderPaymentId(v.providerPaymentId());
        t.setVerifiedAt(now);
        t.setUpdatedAt(now);
        transactions.save(t);

        switch (order.getStatus()) {
            case PENDING, EXPIRED, CANCELLED, FAILED -> {
                order.setStatus(OrderStatus.PAID);
                order.setPaidAt(now);
                order.setUpdatedAt(now);
                orders.save(order);
                entitlements.grant(order.getUserId(), order.getBookId(), order.getId(), EntitlementSource.PURCHASE);
                audit.system("ORDER_PAID", "Order", order.getId(),
                        "provider=" + provider.id() + " amount=" + t.getAmount() + " " + t.getCurrency());
                return new CallbackResult(order.getId(), CallbackStatus.PAID);
            }
            case PAID -> {
                audit.system("DUPLICATE_PAYMENT_NEEDS_REFUND", "PaymentTransaction", t.getId(), "order=" + order.getId());
                log.warn("Duplicate verified payment {} for already paid order {}", t.getId(), order.getId());
                return new CallbackResult(order.getId(), CallbackStatus.PAID);
            }
            default -> {
                audit.system("PAYMENT_AFTER_REFUND_NEEDS_REVIEW", "PaymentTransaction", t.getId(), "order=" + order.getId());
                return new CallbackResult(order.getId(), CallbackStatus.FAILED);
            }
        }
    }

    private static CallbackStatus statusOf(PaymentTransaction t, PurchaseOrder order) {
        return switch (t.getStatus()) {
            case SUCCEEDED, REFUNDED, DISPUTED -> CallbackStatus.PAID;
            case CANCELLED -> CallbackStatus.CANCELLED;
            case FAILED -> CallbackStatus.FAILED;
            case INITIATED -> CallbackStatus.PENDING;
        };
    }

    // ------------------------------------------------------------------ webhooks (refund / dispute)

    /** Applies a signed gateway notification. Unknown or not-yet-settled references are ignored. */
    public void handleWebhook(String providerId, Map<String, String> headers, byte[] body) {
        PaymentProvider provider = providers.forCallback(providerId);
        WebhookEvent event;
        try {
            event = provider.parseWebhook(headers, body).orElseThrow(() -> ApiException.notFound("NOT_FOUND", "Not found"));
        } catch (PaymentProvider.InvalidWebhookException e) {
            log.warn("Rejected webhook for {}: {}", provider.id(), e.getMessage());
            throw ApiException.unauthorized("INVALID_SIGNATURE", "Invalid webhook signature");
        }
        tx.executeWithoutResult(s -> {
            PaymentTransaction t = transactions.findByProviderAndReferenceForUpdate(provider.id(), event.reference()).orElse(null);
            if (t == null) {
                return;
            }
            PurchaseOrder order = orders.findByIdForUpdate(t.getOrderId()).orElseThrow();
            PaymentStatus target = event.type() == PaymentProvider.EventType.REFUNDED ? PaymentStatus.REFUNDED : PaymentStatus.DISPUTED;
            if (t.getStatus() == target || (t.getStatus() != PaymentStatus.SUCCEEDED && t.getStatus() != PaymentStatus.DISPUTED)) {
                return; // duplicate delivery, or nothing was ever paid
            }
            applyReversal(t, order, target, "webhook " + event.eventId());
        });
    }

    /** Admin-initiated refund bookkeeping. The money itself is returned in the gateway's panel. */
    public void refund(UUID adminId, UUID orderId, String reason) {
        tx.executeWithoutResult(s -> {
            List<PaymentTransaction> txs = transactions.findByOrderIdForUpdate(orderId);
            PurchaseOrder order = orders.findByIdForUpdate(orderId)
                    .orElseThrow(() -> ApiException.notFound("ORDER_NOT_FOUND", "Order not found"));
            if (order.getStatus() == OrderStatus.REFUNDED) {
                return;
            }
            if (order.getStatus() != OrderStatus.PAID && order.getStatus() != OrderStatus.DISPUTED) {
                throw ApiException.conflict("ORDER_NOT_REFUNDABLE", "Only paid orders can be refunded");
            }
            for (PaymentTransaction t : txs) {
                if (t.getStatus() == PaymentStatus.SUCCEEDED || t.getStatus() == PaymentStatus.DISPUTED) {
                    t.setStatus(PaymentStatus.REFUNDED);
                    t.setUpdatedAt(Instant.now(clock));
                    transactions.save(t);
                }
            }
            order.setStatus(OrderStatus.REFUNDED);
            order.setUpdatedAt(Instant.now(clock));
            orders.save(order);
            entitlements.revokeForOrder(orderId, "refund");
            audit.admin(adminId, "ORDER_REFUNDED", "Order", orderId, truncate(reason));
        });
    }

    private void applyReversal(PaymentTransaction t, PurchaseOrder order, PaymentStatus target, String why) {
        Instant now = Instant.now(clock);
        t.setStatus(target);
        t.setUpdatedAt(now);
        transactions.save(t);
        order.setStatus(target == PaymentStatus.REFUNDED ? OrderStatus.REFUNDED : OrderStatus.DISPUTED);
        order.setUpdatedAt(now);
        orders.save(order);
        entitlements.revokeForOrder(order.getId(), target.name().toLowerCase(Locale.ROOT));
        audit.system("ORDER_" + target.name(), "Order", order.getId(), why);
    }

    // ------------------------------------------------------------------ reconciliation

    /**
     * Callbacks can get lost (phone died, browser closed). Open attempts older than two minutes are
     * re-verified with the gateway, so a payment that really happened still grants access.
     */
    @Scheduled(fixedDelay = 300_000, initialDelay = 120_000)
    public void reconcile() {
        reconcileOnce();
    }

    /** One reconciliation pass; returns how many open attempts were examined. */
    public int reconcileOnce() {
        Instant now = Instant.now(clock);
        List<PaymentTransaction> open = transactions.findOpenBetween(now.minus(Duration.ofHours(24)),
                now.minus(Duration.ofMinutes(2)), PageRequest.of(0, 50));
        for (PaymentTransaction t : open) {
            try {
                PaymentProvider provider = providers.forCallback(t.getProvider());
                tx.execute(s -> settle(provider, t.getProviderReference(), Map.of(), false));
            } catch (RuntimeException e) {
                log.warn("Reconciliation of transaction {} failed: {}", t.getId(), e.getClass().getSimpleName());
            }
        }
        return open.size();
    }

    private static String truncate(String s) {
        return s == null ? null : s.substring(0, Math.min(s.length(), 200));
    }
}
