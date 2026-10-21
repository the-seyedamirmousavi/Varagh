<?php

namespace App\Services\Commerce;

use App\Models\Book;
use App\Models\Order;
use App\Models\PaymentTransaction;
use App\Services\AuditService;
use App\Services\Catalog\CatalogService;
use App\Support\ApiException;
use App\Support\CurrentInstall;
use App\Support\Util;
use Carbon\Carbon;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Purchase flow: create an order (server-side price) -> start a payment -> the user pays in the
 * browser -> poll the order. The order only becomes PAID through gateway verification on the server.
 */
class OrderService
{
    public function __construct(
        private readonly CatalogService $catalog,
        private readonly EntitlementService $entitlements,
        private readonly AuditService $audit,
        private readonly DiscountService $discounts,
    ) {
    }

    /**
     * Creates (or returns) the pending order for this reader and book. The price is read from the
     * catalog here, on the server; the client sends only the book id.
     */
    public function create(string $userId, string $bookId, ?string $idempotencyKey): array
    {
        $key = $this->normalizeKey($idempotencyKey);
        if ($key !== null) {
            $replay = Order::where('user_id', $userId)->where('idempotency_key', $key)->first();
            if ($replay !== null) {
                if ($replay->book_id !== $bookId) {
                    throw ApiException::conflict('IDEMPOTENCY_KEY_REUSED', 'This Idempotency-Key was used for another book');
                }

                return $this->view($replay);
            }
        }
        $book = $this->catalog->visibleBook($bookId);
        if (! $book->has_pdf && ! $book->audiobookAvailable()) {
            throw ApiException::conflict('NOT_PURCHASABLE', 'This book is not available for purchase yet');
        }
        if ($this->entitlements->isBlocked($userId, $bookId)) {
            throw ApiException::forbidden('ACCESS_BLOCKED', 'Access to this book has been closed for your account');
        }
        if ($this->entitlements->hasAccess($userId, $bookId)) {
            throw ApiException::conflict('ALREADY_OWNED', 'You already own this book');
        }

        $installId = CurrentInstall::id();
        $deal = $this->discounts->best($book, $installId, $userId);
        $amount = $deal['final'] ?? (int) $book->price_amount;

        try {
            $order = DB::transaction(function () use ($userId, $bookId, $book, $key, $deal, $amount, $installId) {
                $now = Carbon::now();
                $open = Order::where('user_id', $userId)->where('book_id', $bookId)->where('status', 'PENDING')->first();
                if ($open !== null) {
                    $stale = ! $open->expires_at->isAfter($now)
                        || $open->amount !== $amount
                        || $open->currency !== $book->price_currency;
                    if (! $stale) {
                        return $open;
                    }
                    // The price changed (or the order timed out): the old order must not be payable at the old price.
                    $this->closeUnpaid($open, $open->expires_at->isAfter($now) ? 'CANCELLED' : 'EXPIRED');
                }
                $order = Order::create([
                    'user_id' => $userId,
                    'book_id' => $bookId,
                    'status' => 'PENDING',
                    'amount' => $amount,
                    'original_amount' => $deal === null ? null : (int) $book->price_amount,
                    'discount_id' => $deal['discount']->id ?? null,
                    'currency' => $book->price_currency,
                    'idempotency_key' => $key,
                    'expires_at' => $now->copy()->addMinutes((int) config('varagh.store.order_ttl_minutes')),
                ]);
                $this->audit->user($userId, 'ORDER_CREATED', 'Order', $order->id,
                    "book={$bookId} amount={$order->amount} {$order->currency}");
                if ($order->amount === 0) {
                    $order->status = 'PAID';
                    $order->paid_at = $now;
                    $order->save();
                    $this->entitlements->grant($userId, $bookId, $order->id, 'FREE');
                    if ($deal !== null) {
                        $this->discounts->redeem($deal['discount'], $book, $installId, $userId, $order->id, (int) $book->price_amount, 0);
                    }
                    $this->audit->user($userId, 'ORDER_PAID_FREE', 'Order', $order->id);
                }

                return $order;
            });
        } catch (UniqueConstraintViolationException) {
            // A concurrent request created the open order first.
            throw ApiException::conflict('ORDER_CONFLICT', 'Another purchase of this book is in progress, retry');
        }

        return $this->view($order);
    }

    public function get(string $userId, string $orderId): array
    {
        return $this->view($this->owned($userId, $orderId));
    }

    public function list(string $userId, int $page, int $size): array
    {
        $page = Util::clampPage($page);
        $size = Util::clampSize($size, 50);
        $query = Order::where('user_id', $userId)->orderByDesc('created_at');
        $total = (clone $query)->count();

        return Util::page($query->forPage($page + 1, $size)->get()->map(fn (Order $o) => $this->view($o))->all(), $page, $size, $total);
    }

    public function cancel(string $userId, string $orderId): array
    {
        return DB::transaction(function () use ($userId, $orderId) {
            $order = Order::where('id', $orderId)->where('user_id', $userId)->lockForUpdate()->first()
                ?? throw ApiException::notFound('ORDER_NOT_FOUND', 'Order not found');
            if ($order->status === 'CANCELLED') {
                return $this->view($order);
            }
            if ($order->status !== 'PENDING') {
                throw ApiException::conflict('ORDER_NOT_CANCELLABLE', 'This order can no longer be cancelled');
            }
            $this->closeUnpaid($order, 'CANCELLED');
            $this->audit->user($userId, 'ORDER_CANCELLED', 'Order', $order->id);

            return $this->view($order);
        });
    }

    /**
     * Stops an unpaid order. Its open payment attempts are deliberately left INITIATED: a payment already
     * in flight at the gateway is still honoured if its verification succeeds, because money must never
     * be taken for nothing.
     */
    public function closeUnpaid(Order $order, string $status): void
    {
        $order->status = $status;
        $order->save();
    }

    /** Orders left unpaid past their deadline stop being "open", freeing the reader to start a fresh one. */
    public function expireStale(): int
    {
        $stale = Order::where('status', 'PENDING')->where('expires_at', '<', Carbon::now()->format('Y-m-d H:i:s.u'))->get();
        foreach ($stale as $order) {
            $order->status = 'EXPIRED';
            $order->save();
        }
        if ($stale->isNotEmpty()) {
            Log::info('Expired '.$stale->count().' unpaid orders');
        }

        return $stale->count();
    }

    public function owned(string $userId, string $orderId): Order
    {
        // Another reader's order is reported as missing, not forbidden: ids reveal nothing.
        $order = \Illuminate\Support\Str::isUuid($orderId) ? Order::where('id', $orderId)->where('user_id', $userId)->first() : null;

        return $order ?? throw ApiException::notFound('ORDER_NOT_FOUND', 'Order not found');
    }

    public function view(Order $o): array
    {
        $title = Book::whereKey($o->book_id)->value('title');
        $last = PaymentTransaction::where('order_id', $o->id)->orderByDesc('created_at')->first();
        $granted = $o->status === 'PAID' && $this->entitlements->hasAccess($o->user_id, $o->book_id);

        return Util::compact([
            'id' => $o->id,
            'bookId' => $o->book_id,
            'bookTitle' => $title,
            'price' => ['amount' => (int) $o->amount, 'currency' => $o->currency],
            'status' => $o->status,
            'createdAt' => Util::ms($o->created_at),
            'paidAt' => Util::ms($o->paid_at),
            'expiresAt' => Util::ms($o->expires_at),
            'granted' => $granted,
            'payment' => $last === null ? null : Util::compact([
                'transactionId' => $last->id, 'provider' => $last->provider, 'status' => $last->status,
            ]),
        ]);
    }

    private function normalizeKey(?string $key): ?string
    {
        if ($key === null || trim($key) === '') {
            return null;
        }
        $trimmed = trim($key);
        if (mb_strlen($trimmed) > 80) {
            throw ApiException::invalid('INVALID_IDEMPOTENCY_KEY', 'Idempotency-Key is at most 80 characters');
        }

        return $trimmed;
    }
}
