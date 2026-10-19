package com.mid.varagh.server.commerce.payment;

import java.util.Map;
import java.util.Optional;
import java.util.UUID;

/**
 * A payment gateway. The purchase domain only talks to this interface, so gateways can be added,
 * configured or replaced without touching orders or entitlements.
 *
 * Trust rule: the only thing that may mark a payment successful is {@link #verify}, a server-to-server
 * call to the gateway (or, for a signed webhook, {@link #parseWebhook}). Browser callback parameters
 * and anything the Android app reports are hints for finding the transaction, never proof.
 */
public interface PaymentProvider {

    /** Stable id stored in payment_transactions.provider and used in callback URLs (lower-cased). */
    String id();

    /** False when the provider is switched off or lacks credentials. */
    boolean isEnabled();

    /** Whether orders in [currency] can be paid through this provider. */
    boolean supportsCurrency(String currency);

    record InitiateRequest(UUID orderId, UUID transactionId, long amount, String currency, String description,
                           String callbackUrl) {
    }

    /** [reference] is the gateway's id for this attempt; [paymentUrl] is where the user pays. */
    record Initiated(String reference, String paymentUrl) {
    }

    Initiated initiate(InitiateRequest request) throws ProviderException;

    /** Where the user can (re)open the payment page for an existing reference. */
    String paymentUrl(String reference);

    /** Picks the attempt reference out of the browser callback's parameters (case-insensitive names). */
    Optional<String> extractReference(Map<String, String> callbackParams);

    /** True if the callback says the user abandoned the payment (no verification needed or possible). */
    boolean isCancelled(Map<String, String> callbackParams);

    record VerifyRequest(String reference, long amount, String currency) {
    }

    enum Outcome {SUCCEEDED, FAILED, PENDING}

    /** [providerPaymentId] is the gateway's settled-payment id; present only for SUCCEEDED. */
    record Verification(Outcome outcome, String providerPaymentId, String failureReason) {
        public static Verification succeeded(String paymentId) {
            return new Verification(Outcome.SUCCEEDED, paymentId, null);
        }

        public static Verification failed(String reason) {
            return new Verification(Outcome.FAILED, null, reason);
        }

        public static Verification pending(String reason) {
            return new Verification(Outcome.PENDING, null, reason);
        }
    }

    /** Asks the gateway whether [request.reference] was paid for exactly [request.amount]. Never throws for gateway errors. */
    Verification verify(VerifyRequest request);

    enum EventType {REFUNDED, DISPUTED}

    record WebhookEvent(String eventId, String reference, EventType type) {
    }

    /**
     * Authenticates and parses an asynchronous notification (refund/dispute). Providers without
     * webhooks return empty. An invalid signature must throw {@link InvalidWebhookException}.
     */
    default Optional<WebhookEvent> parseWebhook(Map<String, String> headers, byte[] body) {
        return Optional.empty();
    }

    class ProviderException extends Exception {
        public ProviderException(String message, Throwable cause) {
            super(message, cause);
        }

        public ProviderException(String message) {
            super(message);
        }
    }

    class InvalidWebhookException extends RuntimeException {
        public InvalidWebhookException(String message) {
            super(message);
        }
    }
}
