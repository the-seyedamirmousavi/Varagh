<?php

namespace App\Services\Commerce\Payment;

/**
 * A payment gateway. The purchase domain only talks to this interface, so gateways can be added,
 * configured or replaced without touching orders or entitlements.
 *
 * Trust rule: the only thing that may mark a payment successful is verify(), a server-to-server call to
 * the gateway (or, for a signed webhook, parseWebhook()). Browser callback parameters and anything the
 * Android app reports are hints for finding the transaction, never proof.
 */
interface PaymentProvider
{
    /** Paying by an Iranian bank card (Shetab) through a web gateway. */
    public const CARD = 'CARD';

    /** Paying in a cryptocurrency through a crypto gateway (priced in USD). */
    public const CRYPTO = 'CRYPTO';

    /** Stable id stored in payment_transactions.provider and used in callback URLs (lower-cased). */
    public function id(): string;

    /** How the payer pays: CARD or CRYPTO. */
    public function method(): string;

    /** False when the provider is switched off or lacks credentials. */
    public function isEnabled(): bool;

    /** Whether orders in [$currency] can be paid through this provider. */
    public function supportsCurrency(string $currency): bool;

    /**
     * @param  array{orderId: string, transactionId: string, amount: int, currency: string, description: string, callbackUrl: string}  $request
     * @return array{reference: string, paymentUrl: string} the gateway's id for this attempt and where the user pays
     *
     * @throws ProviderException
     */
    public function initiate(array $request): array;

    /** Where the user can (re)open the payment page for an existing reference. */
    public function paymentUrl(string $reference): string;

    /** Picks the attempt reference out of the browser callback's parameters (case-insensitive names). */
    public function extractReference(array $callbackParams): ?string;

    /** True if the callback says the user abandoned the payment (no verification needed or possible). */
    public function isCancelled(array $callbackParams): bool;

    /**
     * Asks the gateway whether [$reference] was paid for exactly [$amount]. Never throws for gateway errors.
     *
     * @return array{outcome: 'SUCCEEDED'|'FAILED'|'PENDING', paymentId: ?string, reason: ?string}
     */
    public function verify(string $reference, int $amount, string $currency): array;

    /**
     * Authenticates and parses an asynchronous notification (refund/dispute). Providers without webhooks
     * return null. An invalid signature must throw InvalidWebhookException.
     *
     * @return array{eventId: string, reference: string, type: 'REFUNDED'|'DISPUTED'}|null
     */
    public function parseWebhook(array $headers, string $body): ?array;
}
