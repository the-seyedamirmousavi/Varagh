<?php

namespace App\Services\Commerce\Payment;

use App\Support\ApiException;

/** Lookup of the configured gateways. */
class PaymentProviders
{
    /** @var array<string, PaymentProvider> */
    private array $byId = [];

    public function __construct(ZarinpalPaymentProvider $zarinpal, SandboxPaymentProvider $sandbox)
    {
        foreach ([$zarinpal, $sandbox] as $provider) {
            $this->byId[strtoupper($provider->id())] = $provider;
        }
    }

    /** The requested provider, or the configured default. Throws if it is unknown or switched off. */
    public function require(?string $requested): PaymentProvider
    {
        $id = $requested === null || trim($requested) === ''
            ? strtoupper((string) config('varagh.payment.default_provider')) : strtoupper(trim($requested));
        $provider = $this->byId[$id] ?? null;
        if ($provider === null || ! $provider->isEnabled()) {
            throw ApiException::invalid('PAYMENT_PROVIDER_UNAVAILABLE', 'This payment method is not available');
        }

        return $provider;
    }

    /** For callbacks: unknown or disabled providers are simply 404. */
    public function forCallback(string $id): PaymentProvider
    {
        $provider = $this->byId[strtoupper($id)] ?? null;
        if ($provider === null || ! $provider->isEnabled()) {
            throw ApiException::notFound('NOT_FOUND', 'Not found');
        }

        return $provider;
    }

    /** @return list<string> */
    public function enabledIds(): array
    {
        $ids = array_map(fn (PaymentProvider $p) => $p->id(), array_filter($this->byId, fn (PaymentProvider $p) => $p->isEnabled()));
        sort($ids);

        return array_values($ids);
    }
}
