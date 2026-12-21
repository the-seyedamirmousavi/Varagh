<?php

namespace App\Services\Commerce\Payment;

use App\Models\Book;
use App\Models\Discount;
use App\Services\Commerce\DiscountService;
use App\Models\Order;
use App\Models\PaymentTransaction;
use App\Services\AuditService;
use App\Services\Commerce\EntitlementService;
use App\Support\ApiException;
use App\Support\PublicUrls;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * The purchase state machine.
 *
 * Rules that keep it safe:
 *  - Only a gateway verification (server-to-server) or a signed webhook changes money state. No endpoint
 *    accepts "the app says it paid".
 *  - Settlement is idempotent: the transaction row is locked, and only an INITIATED transaction can
 *    settle, so repeated or concurrent callbacks produce one payment, one PAID order, one entitlement.
 *  - The amount verified at the gateway is the amount stored on our transaction, which was copied from the
 *    order's server-side price snapshot; the client never supplies an amount.
 *  - A verified payment is honoured even if the order expired meanwhile: customers are never charged for
 *    nothing. A second verified payment for an already paid order is recorded and flagged for refund.
 *  - Locks are always taken transaction-row first, order second.
 */
class PaymentService
{
    /** An open gateway session older than this is not reused; a fresh one is created. */
    private const GATEWAY_SESSION_MINUTES = 15;

    public function __construct(
        private readonly PaymentProviders $providers,
        private readonly EntitlementService $entitlements,
        private readonly AuditService $audit,
    ) {
    }

    /** @return list<string> */
    public function enabledProviders(): array
    {
        $providers = $this->providers->enabledIds();
        return app(SepGateway::class)->enabled() ? [...$providers, SepGateway::ID] : $providers;
    }

    // ------------------------------------------------------------------ initiate

    public function initiate(string $userId, string $orderId, ?string $providerId): array
    {
        $sep = app(SepGateway::class);
        $useSep = $sep->enabled() && ($providerId === null || strtoupper($providerId) === SepGateway::ID);
        $provider = $useSep ? null : $this->providers->require($providerId);
        $method = $provider?->id() ?? SepGateway::ID;
        $prepared = DB::transaction(function () use ($userId, $orderId, $provider, $method) {
            $order = Str::isUuid($orderId) ? Order::where('id', $orderId)->where('user_id', $userId)->first() : null;
            if ($order === null) {
                throw ApiException::notFound('ORDER_NOT_FOUND', 'Order not found');
            }
            if ($order->status === 'PAID') {
                throw ApiException::conflict('ALREADY_PAID', 'This order is already paid');
            }
            if ($order->status !== 'PENDING') {
                throw ApiException::conflict('ORDER_NOT_PAYABLE', 'This order can no longer be paid; start a new purchase');
            }
            $book = Book::find($order->book_id);
            if (! $book?->requiresPurchase() || ! $book->isPublishedInStore() || $book->user_publisher_id === $userId
                || $book->price_amount !== $order->amount || $book->price_currency !== $order->currency) {
                throw ApiException::conflict('ORDER_NOT_PAYABLE', 'The listing changed; start a new purchase');
            }
            if ($this->entitlements->hasAccess($userId, $order->book_id) || $this->entitlements->isBlocked($userId, $order->book_id)) {
                throw ApiException::conflict('ORDER_NOT_PAYABLE', 'This account cannot buy this book');
            }
            if (! $order->expires_at->isAfter(Carbon::now())) {
                return ['expired' => true];
            }
            if (! ($provider?->supportsCurrency($order->currency) ?? ($order->currency === 'IRR'))) {
                throw ApiException::invalid('CURRENCY_NOT_SUPPORTED', "This payment method does not support {$order->currency}");
            }
            $existing = $provider === null ? null : PaymentTransaction::where('order_id', $orderId)->where('provider', $method)
                ->where('status', 'INITIATED')->orderByDesc('created_at')->first();
            if ($existing !== null && ! $existing->created_at->isAfter(Carbon::now()->subMinutes(self::GATEWAY_SESSION_MINUTES))) {
                $existing = null;
            }

            return [
                'expired' => false, 'amount' => $order->amount, 'currency' => $order->currency,
                'title' => $book->title, 'existing' => $existing,
            ];
        });
        if ($prepared['expired']) {
            DB::transaction(function () use ($orderId) {
                $o = Order::where('id', $orderId)->lockForUpdate()->first();
                if ($o !== null && $o->status === 'PENDING') {
                    $o->status = 'EXPIRED';
                    $o->save();
                }
            });
            throw ApiException::conflict('ORDER_EXPIRED', 'This order expired; start a new purchase');
        }
        if ($prepared['existing'] !== null) { // same attempt reopened: reuse the gateway session
            $t = $prepared['existing'];

            return ['orderId' => $orderId, 'transactionId' => $t->id, 'provider' => $provider->id(),
                'paymentUrl' => $provider->paymentUrl($t->provider_reference)];
        }

        $transactionId = (string) Str::uuid();
        $callback = PublicUrls::api('/payments/callback/'.strtolower($method));
        try { // the network call happens outside any database transaction
            $initiated = $provider === null ? $sep->initiateAmount($prepared['currency'], (int) $prepared['amount']) : $provider->initiate([
                'orderId' => $orderId, 'transactionId' => $transactionId, 'amount' => (int) $prepared['amount'],
                'currency' => $prepared['currency'], 'description' => $prepared['title'], 'callbackUrl' => $callback,
            ]);
        } catch (ProviderException $e) {
            Log::warning("Payment provider {$method} could not start a payment: ".$e->getMessage());
            throw new ApiException(502, 'PAYMENT_PROVIDER_ERROR', 'The payment gateway is unavailable, try again shortly');
        }
        DB::transaction(function () use ($transactionId, $orderId, $method, $initiated, $prepared, $userId) {
            PaymentTransaction::create([
                'id' => $transactionId, 'order_id' => $orderId, 'provider' => $method, 'status' => 'INITIATED',
                'provider_reference' => $initiated['reference'], 'amount' => (int) $prepared['amount'], 'currency' => $prepared['currency'],
            ]);
            $this->audit->user($userId, 'PAYMENT_INITIATED', 'PaymentTransaction', $transactionId, "order={$orderId} provider={$method}");
        });

        return ['orderId' => $orderId, 'transactionId' => $transactionId, 'provider' => $method, 'paymentUrl' => $initiated['paymentUrl']];
    }

    public function handleSepCallback(array $params): array
    {
        $params = SepReservation::fields($params);
        $match = SepReservation::lookup(PaymentTransaction::query(), $params['ResNum']);
        if (!$match) {
            return ['orderId' => null, 'status' => 'UNKNOWN'];
        }
        [$source, $terminal] = $match;
        return DB::transaction(function () use ($params, $terminal, $source) {
            $attempt = PaymentTransaction::whereKey($source->id)->where('provider', SepGateway::ID)
                ->where('provider_reference', $source->provider_reference)->lockForUpdate()->first();
            if ($attempt === null) {
                return ['orderId' => null, 'status' => 'UNKNOWN'];
            }
            $order = Order::whereKey($attempt->order_id)->lockForUpdate()->firstOrFail();
            $status = ['orderId' => $order->id, 'status' => $order->status === 'PAID' ? 'PAID' : 'PENDING'];
            $reference = $params['RefNum'] ?? null;
            if ($attempt->status !== 'INITIATED' || ($params['State'] ?? null) !== 'OK'
                || ! in_array($params['Status'] ?? null, [2, '2'], true)
                || ! is_string($reference) || ! preg_match('~\A[A-Za-z0-9+/=_-]{1,100}\z~D', $reference)) {
                return $status;
            }
            $hash = hash('sha256', $reference);
            if (DB::table('sep_payment_receipts')->where('reference_hash', $hash)->exists()
                || ! app(SepGateway::class)->verify($reference, $terminal, (int) $attempt->amount)
                || ! DB::table('sep_payment_receipts')->insertOrIgnore(['reference_hash' => $hash, 'order_id' => $attempt->id])) {
                return $status;
            }
            $attempt->fill(['status' => 'SUCCEEDED', 'provider_payment_id' => $reference, 'verified_at' => Carbon::now()])->save();
            if (in_array($order->status, ['PENDING', 'EXPIRED', 'CANCELLED', 'FAILED'], true)) {
                $order->fill(['status' => 'PAID', 'paid_at' => Carbon::now()])->save();
                $this->entitlements->grant($order->user_id, $order->book_id, $order->id, 'PURCHASE');
                app(\App\Services\Accounting\AccountingService::class)->recordBookSale($order);
                $this->audit->system('ORDER_PAID', 'Order', $order->id, 'provider=SEP');

                return ['orderId' => $order->id, 'status' => 'PAID'];
            }
            $this->audit->system('DUPLICATE_PAYMENT_NEEDS_REFUND', 'PaymentTransaction', $attempt->id, "order={$order->id}");

            return $status;
        });
    }

    // ------------------------------------------------------------------ browser callback

    /**
     * The gateway sent the user's browser back. The parameters only identify the attempt.
     *
     * @return array{orderId: ?string, status: string} status: PAID, CANCELLED, FAILED, PENDING, UNKNOWN
     */
    public function handleCallback(string $providerId, array $params): array
    {
        $provider = $this->providers->forCallback($providerId);
        $reference = $provider->extractReference($params);
        if ($reference === null) {
            return ['orderId' => null, 'status' => 'UNKNOWN'];
        }

        return DB::transaction(fn () => $this->settle($provider, $reference, $params, true));
    }

    private function settle(PaymentProvider $provider, string $reference, array $params, bool $interactive): array
    {
        $t = PaymentTransaction::where('provider', $provider->id())->where('provider_reference', $reference)->lockForUpdate()->first();
        if ($t === null) {
            return ['orderId' => null, 'status' => 'UNKNOWN'];
        }
        $order = Order::where('id', $t->order_id)->lockForUpdate()->firstOrFail();
        if ($t->status !== 'INITIATED') { // replay: report the settled state, change nothing
            return ['orderId' => $order->id, 'status' => $this->statusOf($t)];
        }
        $now = Carbon::now();
        if ($interactive && $provider->isCancelled($params)) {
            $t->status = 'CANCELLED';
            $t->save();
            $this->audit->system('PAYMENT_CANCELLED', 'PaymentTransaction', $t->id, "order={$order->id}");

            return ['orderId' => $order->id, 'status' => 'CANCELLED'];
        }

        $v = $provider->verify($reference, (int) $t->amount, $t->currency);
        if ($v['outcome'] === 'PENDING') {
            return ['orderId' => $order->id, 'status' => 'PENDING'];
        }
        if ($v['outcome'] === 'FAILED') {
            $graceEnds = $t->created_at->copy()->addMinutes((int) config('varagh.store.order_ttl_minutes') + 10);
            if (! $interactive && $now->isBefore($graceEnds)) {
                return ['orderId' => $order->id, 'status' => 'PENDING']; // may still be paid
            }
            $t->status = 'FAILED';
            $t->failure_reason = $this->truncate($v['reason']);
            $t->save();
            $this->audit->system('PAYMENT_FAILED', 'PaymentTransaction', $t->id, "order={$order->id} reason=".$this->truncate($v['reason']));

            return ['orderId' => $order->id, 'status' => 'FAILED'];
        }

        // ---- verified by the gateway ----
        if (PaymentTransaction::where('provider', $provider->id())->where('provider_payment_id', $v['paymentId'])->exists()) {
            $t->status = 'FAILED';
            $t->failure_reason = 'Gateway payment id already used';
            $t->save();
            $this->audit->system('PAYMENT_REPLAY_REJECTED', 'PaymentTransaction', $t->id, "order={$order->id}");

            return ['orderId' => $order->id, 'status' => 'FAILED'];
        }
        $t->status = 'SUCCEEDED';
        $t->provider_payment_id = $v['paymentId'];
        $t->verified_at = $now;
        $t->save();

        switch ($order->status) {
            case 'PENDING':
            case 'EXPIRED':
            case 'CANCELLED':
            case 'FAILED':
                $order->status = 'PAID';
                $order->paid_at = $now;
                $order->save();
                $this->entitlements->grant($order->user_id, $order->book_id, $order->id, 'PURCHASE');
                if ($order->discount_id !== null && ($discount = Discount::find($order->discount_id)) !== null && ($book = Book::find($order->book_id)) !== null) {
                    app(DiscountService::class)->redeem($discount, $book, null, $order->user_id, $order->id, (int) $order->original_amount, (int) $order->amount);
                }
                $this->audit->system('ORDER_PAID', 'Order', $order->id, "provider={$provider->id()} amount={$t->amount} {$t->currency}");
                app(\App\Services\Accounting\AccountingService::class)->recordBookSale($order);

                return ['orderId' => $order->id, 'status' => 'PAID'];
            case 'PAID':
                $this->audit->system('DUPLICATE_PAYMENT_NEEDS_REFUND', 'PaymentTransaction', $t->id, "order={$order->id}");
                Log::warning("Duplicate verified payment {$t->id} for already paid order {$order->id}");

                return ['orderId' => $order->id, 'status' => 'PAID'];
            default:
                $this->audit->system('PAYMENT_AFTER_REFUND_NEEDS_REVIEW', 'PaymentTransaction', $t->id, "order={$order->id}");

                return ['orderId' => $order->id, 'status' => 'FAILED'];
        }
    }

    private function statusOf(PaymentTransaction $t): string
    {
        return match ($t->status) {
            'SUCCEEDED', 'REFUNDED', 'DISPUTED' => 'PAID',
            'CANCELLED' => 'CANCELLED',
            'FAILED' => 'FAILED',
            default => 'PENDING',
        };
    }

    // ------------------------------------------------------------------ webhooks (refund / dispute)

    /** Applies a signed gateway notification. Unknown or not-yet-settled references are ignored. */
    public function handleWebhook(string $providerId, array $headers, string $body): void
    {
        $provider = $this->providers->forCallback($providerId);
        try {
            $event = $provider->parseWebhook($headers, $body) ?? throw ApiException::notFound('NOT_FOUND', 'Not found');
        } catch (InvalidWebhookException $e) {
            Log::warning("Rejected webhook for {$provider->id()}: ".$e->getMessage());
            throw ApiException::unauthorized('INVALID_SIGNATURE', 'Invalid webhook signature');
        }
        DB::transaction(function () use ($provider, $event) {
            $t = PaymentTransaction::where('provider', $provider->id())->where('provider_reference', $event['reference'])->lockForUpdate()->first();
            if ($t === null) {
                return;
            }
            $order = Order::where('id', $t->order_id)->lockForUpdate()->firstOrFail();
            $target = $event['type'] === 'REFUNDED' ? 'REFUNDED' : 'DISPUTED';
            if ($t->status === $target || ! in_array($t->status, ['SUCCEEDED', 'DISPUTED'], true)) {
                return; // duplicate delivery, or nothing was ever paid
            }
            $this->applyReversal($t, $order, $target, 'webhook '.$event['eventId']);
        });
    }

    /** Admin-initiated refund bookkeeping. The money itself is returned in the gateway's panel. */
    public function refund(string $adminId, string $orderId, ?string $reason): void
    {
        DB::transaction(function () use ($adminId, $orderId, $reason) {
            $txs = PaymentTransaction::where('order_id', $orderId)->orderBy('created_at')->lockForUpdate()->get();
            $order = (Str::isUuid($orderId) ? Order::where('id', $orderId)->lockForUpdate()->first() : null)
                ?? throw ApiException::notFound('ORDER_NOT_FOUND', 'Order not found');
            if ($order->status === 'REFUNDED') {
                return;
            }
            if (! in_array($order->status, ['PAID', 'DISPUTED'], true)) {
                throw ApiException::conflict('ORDER_NOT_REFUNDABLE', 'Only paid orders can be refunded');
            }
            foreach ($txs as $t) {
                if (in_array($t->status, ['SUCCEEDED', 'DISPUTED'], true)) {
                    $t->status = 'REFUNDED';
                    $t->save();
                }
            }
            $order->status = 'REFUNDED';
            $order->save();
            $this->entitlements->revokeForOrder($orderId, 'refund');
            $this->audit->admin($adminId, 'ORDER_REFUNDED', 'Order', $orderId, $this->truncate($reason));
        });
    }

    private function applyReversal(PaymentTransaction $t, Order $order, string $target, string $why): void
    {
        $t->status = $target;
        $t->save();
        $order->status = $target === 'REFUNDED' ? 'REFUNDED' : 'DISPUTED';
        $order->save();
        $this->entitlements->revokeForOrder($order->id, strtolower($target));
        $this->audit->system('ORDER_'.$target, 'Order', $order->id, $why);
    }

    // ------------------------------------------------------------------ reconciliation

    /**
     * Callbacks can get lost (phone died, browser closed). Open attempts older than two minutes are
     * re-verified with the gateway, so a payment that really happened still grants access.
     *
     * @return int how many open attempts were examined
     */
    public function reconcileOnce(): int
    {
        $now = Carbon::now();
        $open = PaymentTransaction::where('status', 'INITIATED')
            ->where('provider', '<>', SepGateway::ID)
            ->where('created_at', '<', $now->copy()->subMinutes(2)->format('Y-m-d H:i:s.u'))
            ->where('created_at', '>', $now->copy()->subHours(24)->format('Y-m-d H:i:s.u'))
            ->orderBy('created_at')->limit(50)->get();
        foreach ($open as $t) {
            try {
                $provider = $this->providers->forCallback($t->provider);
                DB::transaction(fn () => $this->settle($provider, $t->provider_reference, [], false));
            } catch (Throwable $e) {
                Log::warning("Reconciliation of transaction {$t->id} failed: ".class_basename($e));
            }
        }

        return $open->count();
    }

    private function truncate(?string $s): ?string
    {
        return $s === null ? null : mb_substr($s, 0, 200);
    }
}
