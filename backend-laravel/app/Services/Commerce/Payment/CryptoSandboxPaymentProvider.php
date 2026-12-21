<?php

namespace App\Services\Commerce\Payment;

/**
 * A simulated crypto gateway for development and tests, priced in US dollars like real crypto gateways (which
 * then let the payer choose USDT, TRX, BTC...). It shares the sandbox's payment page and its rule that only the
 * gateway side knows whether a payment happened. Refused in production like the sandbox.
 *
 * A real crypto gateway (NOWPayments, Cryptomus, ...) is a class like this one: implement PaymentProvider with
 * method() = CRYPTO, supportsCurrency('USD'), an invoice in initiate() and a server-side check in verify(); add it
 * to PaymentProviders, and name it in VARAGH_CRYPTO_PROVIDER.
 */
class CryptoSandboxPaymentProvider extends SandboxPaymentProvider
{
    public const ID = 'CRYPTO_SANDBOX';

    public function id(): string
    {
        return self::ID;
    }

    public function method(): string
    {
        return self::CRYPTO;
    }

    public function isEnabled(): bool
    {
        return (bool) config('varagh.payment.crypto_sandbox.enabled');
    }

    public function supportsCurrency(string $currency): bool
    {
        return strtoupper($currency) === 'USD';
    }
}
