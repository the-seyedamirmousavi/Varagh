<?php

namespace App\Services\Commerce\Payment;

use App\Support\PublicUrls;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use JsonException;

/**
 * A local, simulated gateway for development and automated tests: the "pay" page is served by this
 * server (see SandboxGatewayController). It is refused at startup in production and disabled by default.
 * It behaves like a real gateway in the ways that matter for safety: success is only known to the
 * gateway side (this class), and verify() consults that private state, never the callback parameters.
 *
 * Webhooks are authenticated with HMAC-SHA256 over the raw body in the X-Sandbox-Signature header.
 */
class SandboxPaymentProvider implements PaymentProvider
{
    public const ID = 'SANDBOX';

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
        return (bool) config('varagh.payment.sandbox.enabled');
    }

    public function supportsCurrency(string $currency): bool
    {
        return true;
    }

    public function initiate(array $request): array
    {
        $reference = 'SBX-'.Str::uuid();
        $this->put($reference, [
            'reference' => $reference, 'amount' => $request['amount'], 'currency' => $request['currency'],
            'callbackUrl' => $request['callbackUrl'], 'state' => 'OPEN', 'paymentId' => null,
        ]);

        return ['reference' => $reference, 'paymentUrl' => $this->paymentUrl($reference)];
    }

    public function paymentUrl(string $reference): string
    {
        return PublicUrls::api('/payments/sandbox/pay/'.$reference);
    }

    public function extractReference(array $callbackParams): ?string
    {
        $ref = array_change_key_case($callbackParams)['ref'] ?? null;

        return is_string($ref) && trim($ref) !== '' ? $ref : null;
    }

    public function isCancelled(array $callbackParams): bool
    {
        return strcasecmp((string) (array_change_key_case($callbackParams)['status'] ?? ''), 'cancelled') === 0;
    }

    public function verify(string $reference, int $amount, string $currency): array
    {
        $s = $this->session($reference);
        if ($s === null) {
            return Verification::failed('Unknown payment');
        }
        if ($s['state'] === 'PAID') {
            if ($s['amount'] !== $amount || $s['currency'] !== $currency) {
                return Verification::failed('Amount mismatch');
            }

            return Verification::succeeded($s['paymentId']);
        }

        return $s['state'] === 'CANCELLED' ? Verification::failed('Cancelled') : Verification::pending('Not paid yet');
    }

    // ---- the simulated gateway side ----

    public function session(string $reference): ?array
    {
        return Cache::get('sandbox-session-'.$reference);
    }

    /** What the user does on the fake gateway page. Returns the callback URL to send the browser to. */
    public function complete(string $reference, bool $pay): ?string
    {
        $s = $this->session($reference);
        if ($s === null) {
            return null;
        }
        if ($s['state'] === 'OPEN') {
            $s['state'] = $pay ? 'PAID' : 'CANCELLED';
            $s['paymentId'] = $pay ? 'SBXPAY-'.Str::uuid() : null;
            $this->put($reference, $s);
        }

        return $s['callbackUrl'].(str_contains($s['callbackUrl'], '?') ? '&' : '?')
            .'ref='.$s['reference'].'&status='.($s['state'] === 'PAID' ? 'ok' : 'cancelled');
    }

    // ---- webhooks ----

    public function parseWebhook(array $headers, string $body): ?array
    {
        $secret = (string) config('varagh.payment.sandbox.webhook_secret');
        if ($secret === '') {
            throw new InvalidWebhookException('Webhooks are not configured');
        }
        $signature = array_change_key_case($headers)['x-sandbox-signature'] ?? null;
        if (! is_string($signature) || ! hash_equals($this->sign($body), $signature)) {
            throw new InvalidWebhookException('Bad signature');
        }
        try {
            $json = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
            $type = strtoupper((string) ($json['type'] ?? ''));
            if (! in_array($type, ['REFUNDED', 'DISPUTED'], true)) {
                throw new InvalidWebhookException('Malformed event');
            }

            return ['eventId' => (string) ($json['eventId'] ?? ''), 'reference' => (string) ($json['reference'] ?? ''), 'type' => $type];
        } catch (JsonException) {
            throw new InvalidWebhookException('Malformed event');
        }
    }

    /** Hex HMAC-SHA256 of [$body] with the webhook secret (also used by tests to sign events). */
    public function sign(string $body): string
    {
        return hash_hmac('sha256', $body, (string) config('varagh.payment.sandbox.webhook_secret'));
    }

    private function put(string $reference, array $session): void
    {
        Cache::put('sandbox-session-'.$reference, $session, now()->addDay());
    }
}
