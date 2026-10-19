<?php

namespace App\Http\Controllers;

use App\Services\Commerce\OrderService;
use App\Services\Commerce\Payment\PaymentService;
use App\Support\CurrentUser;
use App\Support\Util;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Purchase flow: create an order (server-side price) -> start a payment -> the user pays in the browser ->
 * poll the order. The order only becomes PAID through gateway verification on the server.
 */
class OrderController extends Controller
{
    public function __construct(private readonly OrderService $orders, private readonly PaymentService $payments)
    {
    }

    /**
     * Create an order for a book at the current server-side price. Only the book id is read from the
     * body. Send an Idempotency-Key header to make retries safe. Returns the existing open order if there
     * is one. 409 ALREADY_OWNED if the reader owns the book.
     */
    public function create(Request $request): JsonResponse
    {
        $data = $request->validate(['bookId' => ['required', 'uuid']]);

        return response()->json($this->orders->create(CurrentUser::requireId(), strtolower($data['bookId']), $request->header('Idempotency-Key')), 201);
    }

    /** Order status (poll this after the payment page closes). */
    public function get(string $id): JsonResponse
    {
        return response()->json($this->orders->get(CurrentUser::requireId(), $id));
    }

    /** Start a payment for an open order; open paymentUrl in a browser. */
    public function pay(Request $request, string $id): JsonResponse
    {
        $data = $request->validate(['provider' => ['nullable', 'string', 'max:30']]);

        return response()->json($this->payments->initiate(CurrentUser::requireId(), $id, $data['provider'] ?? null));
    }

    public function cancel(string $id): JsonResponse
    {
        return response()->json($this->orders->cancel(CurrentUser::requireId(), $id));
    }

    public function myOrders(Request $request): JsonResponse
    {
        return response()->json($this->orders->list(CurrentUser::requireId(), (int) $request->query('page', 0), (int) $request->query('size', 20)));
    }

    /** Payment methods currently enabled on this server. */
    public function providers(): JsonResponse
    {
        return response()->json($this->payments->enabledProviders());
    }
}
