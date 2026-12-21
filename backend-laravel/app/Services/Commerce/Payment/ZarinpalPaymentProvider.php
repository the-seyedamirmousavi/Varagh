<?php

namespace App\Services\Commerce\Payment;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Zarinpal (zarinpal.com), the most widely used Iranian web gateway: a redirect flow with server-side
 * verification. API v4: POST request.json -> authority; the user pays at StartPay/{authority}; the
 * gateway redirects the browser to our callback with ?Authority=..&Status=OK|NOK; we then call
 * verify.json with the expected amount. Code 100 = verified, 101 = already verified.
 *
 * The browser's Status is only used to detect cancellation; success is decided by verify.json.
 */
class ZarinpalPaymentProvider implements PaymentProvider
{
    public const ID = 'ZARINPAL';

    private function config(): array
    {
        return (array) config('varagh.payment.zarinpal');
    }

    public function id(): string
    {
        return self::ID;
    }

    public function method(): string
    {
        return self::CARD;
    }

    public function isEnabled(): bool
    {
        $c = $this->config();

        return (bool) $c['enabled'] && $c['merchant_id'] !== '';
    }

    public function supportsCurrency(string $currency): bool
    {
        return strcasecmp($this->config()['currency'], $currency) === 0;
    }

    public function initiate(array $request): array
    {
        $c = $this->config();
        try {
            $response = $this->post($c['request_url'], [
                'merchant_id' => $c['merchant_id'],
                'amount' => $request['amount'],
                'currency' => $c['currency'],
                'callback_url' => $request['callbackUrl'],
                'description' => mb_substr($request['description'], 0, 250),
            ]);
        } catch (Throwable) {
            throw new ProviderException('Zarinpal request failed');
        }
        $data = $response['data'] ?? [];
        $authority = (string) ($data['authority'] ?? '');
        if ((int) ($data['code'] ?? 0) !== 100 || $authority === '') {
            Log::warning('Zarinpal rejected payment request: code='.($response['errors']['code'] ?? '?'));
            throw new ProviderException('Zarinpal rejected the payment request');
        }

        return ['reference' => $authority, 'paymentUrl' => $this->paymentUrl($authority)];
    }

    public function paymentUrl(string $reference): string
    {
        return $this->config()['start_pay_url'].$reference;
    }

    public function extractReference(array $callbackParams): ?string
    {
        $v = array_change_key_case($callbackParams)['authority'] ?? null;

        return is_string($v) && trim($v) !== '' ? $v : null;
    }

    public function isCancelled(array $callbackParams): bool
    {
        $status = array_change_key_case($callbackParams)['status'] ?? null;

        return is_string($status) && strcasecmp($status, 'OK') !== 0;
    }

    public function verify(string $reference, int $amount, string $currency): array
    {
        $c = $this->config();
        try {
            $response = $this->post($c['verify_url'], [
                'merchant_id' => $c['merchant_id'], 'amount' => $amount, 'authority' => $reference,
            ]);
        } catch (Throwable $e) {
            // Network trouble is not a verdict: keep the transaction open so it can be reconciled later.
            Log::warning('Zarinpal verify unreachable: '.class_basename($e));

            return Verification::pending('Gateway unreachable');
        }
        $data = $response['data'] ?? [];
        $code = (int) ($data['code'] ?? 0);
        if ($code === 100 || $code === 101) {
            $ref = $data['ref_id'] ?? null;
            if ($ref === null || trim((string) $ref) === '') {
                return Verification::failed('Gateway returned no payment id');
            }

            return Verification::succeeded((string) $ref);
        }
        $errorCode = (int) ($response['errors']['code'] ?? $code);

        // -50 amount mismatch, -51 payment failed or not completed, -53 authority does not belong to the merchant...
        return Verification::failed('Zarinpal code '.$errorCode);
    }

    public function parseWebhook(array $headers, string $body): ?array
    {
        return null;
    }

    private function post(string $url, array $body): array
    {
        $response = Http::timeout((int) $this->config()['timeout_seconds'])->acceptJson()->asJson()->post($url, $body);
        $json = $response->json();
        if (! is_array($json)) {
            throw new \RuntimeException('Empty response from gateway');
        }

        return $json;
    }
}
