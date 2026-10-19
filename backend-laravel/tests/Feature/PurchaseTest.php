<?php

namespace Tests\Feature;

use App\Services\Commerce\Payment\PaymentService;
use App\Services\Commerce\Payment\SandboxPaymentProvider;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Orders at the server-side price, verified payments, refunds and disputes. */
class PurchaseTest extends TestCase
{
    public function test_order_uses_the_server_side_price_and_ignores_client_supplied_fields(): void
    {
        $admin = $this->registerAdmin();
        $reader = $this->register();
        $book = $this->publishedBook($admin, self::unique('Price'), 75000, self::samplePdf(1024), 0);
        $bookId = $book['id'];

        // The client tries to set its own price, status and owner: all ignored.
        $order = $this->postJson('/v1/orders', ['bookId' => $bookId, 'amount' => 1, 'price' => 1, 'status' => 'PAID', 'userId' => $admin->userId], $this->h($reader))
            ->assertCreated()->json();
        $this->assertSame(75000, $order['price']['amount']);
        $this->assertSame('PENDING', $order['status']);
        $this->assertFalse($order['granted']);
        $this->assertSame(1, $this->rows('orders', ['id' => $order['id'], 'user_id' => $reader->userId]));

        // Repeating the request returns the same open order instead of creating another.
        $this->assertSame($order['id'], $this->createOrder($reader, $bookId)['id']);

        // After the admin changes the price, the stale order is replaced by one at the new price.
        $this->putJson("/v1/admin/books/$bookId", ['title' => $book['title'], 'priceAmount' => 99000], $this->h($admin))->assertOk();
        $repriced = $this->createOrder($reader, $bookId);
        $this->assertNotSame($order['id'], $repriced['id']);
        $this->assertSame(99000, $repriced['price']['amount']);
        $this->assertSame('CANCELLED', $this->orderStatus($reader, $order['id']));
    }

    public function test_a_forged_payment_success_cannot_grant_access(): void
    {
        $admin = $this->registerAdmin();
        $reader = $this->register();
        $bookId = $this->publishedBook($admin, self::unique('Forge'), 40000, self::samplePdf(1024), 0)['id'];
        $orderId = $this->createOrder($reader, $bookId)['id'];
        $reference = $this->startPayment($reader, $orderId);

        // 1. The browser callback claims success, but the user never paid at the gateway.
        $this->get("/v1/payments/callback/sandbox?ref=$reference&status=ok")->assertOk();
        $this->assertSame('PENDING', $this->orderStatus($reader, $orderId));
        $this->getJson("/v1/books/$bookId/content", $this->h($reader))->assertForbidden();

        // 2. Unknown references and made-up statuses change nothing.
        $this->get('/v1/payments/callback/sandbox?ref=SBX-does-not-exist&status=ok')->assertOk();
        $this->get('/v1/payments/callback/sandbox?status=OK')->assertOk();

        // 3. There is simply no endpoint through which the app can declare an order paid.
        $this->postJson("/v1/orders/$orderId/paid", [], $this->h($reader))->assertNotFound();
        $this->postJson("/v1/orders/$orderId/confirm", [], $this->h($reader))->assertNotFound();
        $this->postJson("/v1/orders/$orderId", [], $this->h($reader))->assertStatus(405);

        // 4. A webhook without the gateway's signature is rejected.
        $forged = json_encode(['eventId' => 'e1', 'reference' => $reference, 'type' => 'REFUNDED']);
        $this->call('POST', '/v1/payments/webhooks/sandbox', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_SANDBOX_SIGNATURE' => 'deadbeef'], $forged)
            ->assertUnauthorized();

        $this->assertSame('PENDING', $this->orderStatus($reader, $orderId));
        $this->assertSame(0, $this->rows('entitlements', ['user_id' => $reader->userId]));
    }

    public function test_a_verified_payment_grants_the_entitlement_and_the_content(): void
    {
        $admin = $this->registerAdmin();
        $reader = $this->register();
        $bookId = $this->publishedBook($admin, self::unique('Paid'), 40000, self::samplePdf(3000), 2)['id'];

        $orderId = $this->buyThroughSandbox($reader, $bookId);

        $order = $this->getJson("/v1/orders/$orderId", $this->h($reader))->json();
        $this->assertSame('PAID', $order['status']);
        $this->assertTrue($order['granted']);
        $this->assertSame('SUCCEEDED', $order['payment']['status']);

        $purchases = $this->getJson('/v1/me/purchases', $this->h($reader))->assertOk()->json();
        $this->assertCount(1, $purchases['items']);
        $this->assertSame($bookId, $purchases['items'][0]['book']['id']);
        $this->assertSame(3000, $purchases['items'][0]['pdfSizeBytes']);
        $this->assertTrue($purchases['items'][0]['book']['hasAudiobook']);

        $access = $this->getJson("/v1/books/$bookId/access", $this->h($reader))->json();
        $this->assertTrue($access['owned']);
        $this->assertFalse($access['canPurchase']);
        $this->assertSame(64, strlen($access['pdf']['sha256']));
        $this->assertSame(2, $access['audio']['trackCount']);

        $this->get("/v1/books/$bookId/content", $this->h($reader))->assertOk();
        $this->getJson("/v1/books/$bookId/audio", $this->h($reader))->assertOk();
        // They can't buy it twice.
        $this->postJson('/v1/orders', ['bookId' => $bookId], $this->h($reader))->assertStatus(409)->assertJsonPath('code', 'ALREADY_OWNED');
        // The audit trail recorded who did what.
        $actions = array_column($this->getJson("/v1/admin/audit?entityType=Order&entityId=$orderId", $this->h($admin))->assertOk()->json(), 'action');
        $this->assertContains('ORDER_CREATED', $actions);
        $this->assertContains('ORDER_PAID', $actions);
    }

    public function test_duplicate_callbacks_never_create_duplicate_purchases(): void
    {
        $admin = $this->registerAdmin();
        $reader = $this->register();
        $bookId = $this->publishedBook($admin, self::unique('Dup'), 40000, self::samplePdf(1024), 0)['id'];
        $orderId = $this->createOrder($reader, $bookId)['id'];
        $callback = $this->payAtGateway($this->startPayment($reader, $orderId));

        for ($i = 0; $i < 4; $i++) { // the gateway or the browser retries the callback
            $this->get($callback)->assertOk();
        }
        $this->assertSame('PAID', $this->orderStatus($reader, $orderId));
        $this->assertSame(1, $this->rows('entitlements', ['user_id' => $reader->userId, 'book_id' => $bookId]));
        $this->assertSame(1, $this->rows('payment_transactions', ['order_id' => $orderId, 'status' => 'SUCCEEDED']));
        $this->assertSame(1, $this->rows('audit_log', ['action' => 'ORDER_PAID', 'entity_id' => $orderId]));
    }

    public function test_users_cannot_see_or_act_on_each_others_orders_or_content(): void
    {
        $admin = $this->registerAdmin();
        $alice = $this->register();
        $mallory = $this->register();
        $bookId = $this->publishedBook($admin, self::unique('Idor'), 40000, self::samplePdf(1024), 1)['id'];
        $aliceOrder = $this->buyThroughSandbox($alice, $bookId);

        // Mallory cannot read Alice's order, pay it, cancel it or see it in a list.
        $this->getJson("/v1/orders/$aliceOrder", $this->h($mallory))->assertNotFound();
        $this->postJson("/v1/orders/$aliceOrder/payments", [], $this->h($mallory))->assertNotFound();
        $this->postJson("/v1/orders/$aliceOrder/cancel", [], $this->h($mallory))->assertNotFound();
        $this->assertSame([], $this->getJson('/v1/me/orders', $this->h($mallory))->json('items'));
        $this->assertSame([], $this->getJson('/v1/me/purchases', $this->h($mallory))->json('items'));

        // Nor can she read or hear what Alice bought.
        $this->getJson("/v1/books/$bookId/content", $this->h($mallory))->assertForbidden()->assertJsonPath('code', 'NOT_ENTITLED');
        $this->getJson("/v1/books/$bookId/audio", $this->h($mallory))->assertForbidden();
        // Anonymous callers get a 401, not a hint.
        $this->getJson("/v1/books/$bookId/content")->assertUnauthorized();
        // A user id in the query string or a header changes nothing: the token decides.
        $this->getJson('/v1/me/purchases?userId='.$alice->userId, $this->h($mallory, ['X-User-Id' => $alice->userId]))->assertOk()->assertJsonPath('items', []);
        // Alice's entitlement is untouched.
        $this->get("/v1/books/$bookId/content", $this->h($alice))->assertOk();
    }

    public function test_idempotency_key_makes_order_creation_repeatable(): void
    {
        $admin = $this->registerAdmin();
        $reader = $this->register();
        $bookA = $this->publishedBook($admin, self::unique('IdemA'), 1000, self::samplePdf(512), 0)['id'];
        $bookB = $this->publishedBook($admin, self::unique('IdemB'), 1000, self::samplePdf(512), 0)['id'];
        $headers = $this->h($reader, ['Idempotency-Key' => 'k-1']);
        $first = $this->postJson('/v1/orders', ['bookId' => $bookA], $headers)->assertCreated()->json('id');
        $second = $this->postJson('/v1/orders', ['bookId' => $bookA], $headers)->json('id');
        $this->assertSame($first, $second);
        $this->postJson('/v1/orders', ['bookId' => $bookB], $headers)->assertStatus(409)->assertJsonPath('code', 'IDEMPOTENCY_KEY_REUSED');
    }

    public function test_cancelled_and_abandoned_payments_grant_nothing_and_can_be_retried(): void
    {
        $admin = $this->registerAdmin();
        $reader = $this->register();
        $bookId = $this->publishedBook($admin, self::unique('Cancel'), 40000, self::samplePdf(1024), 0)['id'];
        $orderId = $this->createOrder($reader, $bookId)['id'];
        $reference = $this->startPayment($reader, $orderId);

        // Opening the payment again reuses the same gateway session.
        $this->assertSame($reference, $this->startPayment($reader, $orderId));

        // The user presses Cancel on the gateway page.
        $location = $this->post("/v1/payments/sandbox/pay/$reference/complete", ['result' => 'cancel'])->assertStatus(303)->headers->get('Location');
        $html = $this->get(parse_url($location, PHP_URL_PATH).'?'.parse_url($location, PHP_URL_QUERY))->assertOk()->getContent();
        $this->assertStringContainsString('varagh://payment/result?status=cancelled', $html);
        $this->assertSame('PENDING', $this->orderStatus($reader, $orderId));
        $this->getJson("/v1/books/$bookId/content", $this->h($reader))->assertForbidden();

        // They can try again on the same order and succeed.
        $this->payOrder($reader, $orderId);
        $this->assertSame('PAID', $this->orderStatus($reader, $orderId));

        // A paid order cannot be cancelled afterwards.
        $this->postJson("/v1/orders/$orderId/cancel", [], $this->h($reader))->assertStatus(409);
    }

    public function test_a_lost_callback_is_recovered_by_reconciliation(): void
    {
        $admin = $this->registerAdmin();
        $reader = $this->register();
        $bookId = $this->publishedBook($admin, self::unique('Lost'), 40000, self::samplePdf(1024), 0)['id'];
        $orderId = $this->createOrder($reader, $bookId)['id'];
        $reference = $this->startPayment($reader, $orderId);
        $this->payAtGateway($reference); // the user paid, but the browser never returned to our callback
        $this->assertSame('PENDING', $this->orderStatus($reader, $orderId));

        DB::table('payment_transactions')->where('order_id', $orderId)->update(['created_at' => now()->subMinutes(10)->format('Y-m-d H:i:s.u')]);
        app(PaymentService::class)->reconcileOnce();

        $this->assertSame('PAID', $this->orderStatus($reader, $orderId));
        $this->get("/v1/books/$bookId/content", $this->h($reader))->assertOk();
    }

    private function signedWebhook(string $reference, string $type, string $eventId): void
    {
        $body = json_encode(['eventId' => $eventId, 'reference' => $reference, 'type' => $type]);
        $this->call('POST', '/v1/payments/webhooks/sandbox', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_X_SANDBOX_SIGNATURE' => app(SandboxPaymentProvider::class)->sign($body),
        ], $body)->assertNoContent();
    }

    public function test_signed_refund_webhook_revokes_access_and_is_idempotent(): void
    {
        $admin = $this->registerAdmin();
        $reader = $this->register();
        $bookId = $this->publishedBook($admin, self::unique('Refund'), 40000, self::samplePdf(1024), 1)['id'];
        $orderId = $this->createOrder($reader, $bookId)['id'];
        $reference = $this->payOrder($reader, $orderId);
        $this->get("/v1/books/$bookId/content", $this->h($reader))->assertOk();

        $this->signedWebhook($reference, 'REFUNDED', 'evt-1');
        $this->signedWebhook($reference, 'REFUNDED', 'evt-1'); // delivered twice
        $this->assertSame('REFUNDED', $this->orderStatus($reader, $orderId));
        $this->getJson("/v1/books/$bookId/content", $this->h($reader))->assertForbidden();
        $this->getJson("/v1/books/$bookId/audio", $this->h($reader))->assertForbidden();
        $this->assertSame([], $this->getJson('/v1/me/purchases', $this->h($reader))->json('items'));
        $this->assertSame(1, $this->rows('audit_log', ['action' => 'ORDER_REFUNDED', 'entity_id' => $orderId]));

        // Buying again re-activates the same entitlement row.
        $this->buyThroughSandbox($reader, $bookId);
        $this->get("/v1/books/$bookId/content", $this->h($reader))->assertOk();
        $this->assertSame(1, $this->rows('entitlements', ['user_id' => $reader->userId, 'book_id' => $bookId]));
    }

    public function test_disputes_revoke_access_and_admin_can_refund_and_grant(): void
    {
        $admin = $this->registerAdmin();
        $reader = $this->register();
        $bookId = $this->publishedBook($admin, self::unique('Disp'), 40000, self::samplePdf(1024), 0)['id'];
        $orderId = $this->createOrder($reader, $bookId)['id'];
        $reference = $this->payOrder($reader, $orderId);

        $this->signedWebhook($reference, 'DISPUTED', 'evt-9');
        $this->assertSame('DISPUTED', $this->orderStatus($reader, $orderId));
        $this->getJson("/v1/books/$bookId/content", $this->h($reader))->assertForbidden();

        // Ordinary users cannot refund; the admin can, and the order ends REFUNDED.
        $this->postJson("/v1/admin/orders/$orderId/refund", [], $this->h($reader))->assertForbidden();
        $this->postJson("/v1/admin/orders/$orderId/refund", ['reason' => 'charge-back lost'], $this->h($admin))->assertNoContent();
        $this->assertSame('REFUNDED', $this->orderStatus($reader, $orderId));

        // An admin can grant access manually (support case) and revoke it again.
        $this->postJson('/v1/admin/entitlements', ['email' => $reader->email, 'bookId' => $bookId], $this->h($admin))->assertNoContent();
        $this->get("/v1/books/$bookId/content", $this->h($reader))->assertOk();
        $this->deleteJson("/v1/admin/users/{$reader->userId}/entitlements/$bookId", [], $this->h($admin))->assertNoContent();
        $this->getJson("/v1/books/$bookId/content", $this->h($reader))->assertForbidden();
    }

    public function test_free_books_are_granted_without_a_gateway(): void
    {
        $admin = $this->registerAdmin();
        $reader = $this->register();
        $bookId = $this->publishedBook($admin, self::unique('Free'), 0, self::samplePdf(1024), 0)['id'];
        $order = $this->createOrder($reader, $bookId);
        $this->assertSame('PAID', $order['status']);
        $this->assertTrue($order['granted']);
        $this->get("/v1/books/$bookId/content", $this->h($reader))->assertOk();
        $this->assertSame(1, $this->rows('entitlements', ['user_id' => $reader->userId, 'source' => 'FREE']));
    }

    public function test_books_with_purchases_cannot_be_deleted_but_can_be_archived_and_stay_accessible(): void
    {
        $admin = $this->registerAdmin();
        $reader = $this->register();
        $bookId = $this->publishedBook($admin, self::unique('Keep'), 40000, self::samplePdf(1024), 0)['id'];
        $this->buyThroughSandbox($reader, $bookId);
        $this->deleteJson("/v1/admin/books/$bookId", [], $this->h($admin))->assertStatus(409)->assertJsonPath('code', 'BOOK_HAS_PURCHASES');
        $this->postJson("/v1/admin/books/$bookId/archive", [], $this->h($admin))->assertOk();
        $this->getJson("/v1/books/$bookId")->assertNotFound();
        // The buyer keeps what they bought even though the book left the store.
        $this->get("/v1/books/$bookId/content", $this->h($reader))->assertOk();
    }
}
