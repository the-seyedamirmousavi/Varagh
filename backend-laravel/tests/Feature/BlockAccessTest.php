<?php

namespace Tests\Feature;

use App\Models\Entitlement;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** An admin can close a reader's access to a book by hand, through the API and from the panel, and open it again. */
class BlockAccessTest extends TestCase
{
    private function block($admin, string $userId, string $bookId, ?string $reason = null)
    {
        return $this->postJson("/v1/admin/users/$userId/entitlements/$bookId/block", ['reason' => $reason], $this->h($admin));
    }

    private function unblock($admin, string $userId, string $bookId)
    {
        return $this->deleteJson("/v1/admin/users/$userId/entitlements/$bookId/block", [], $this->h($admin));
    }

    public function test_blocking_a_purchased_book_closes_reading_buying_and_claiming_until_unblocked(): void
    {
        $admin = $this->registerAdmin();
        $reader = $this->register();
        $pdf = self::samplePdf(4000);
        $bookId = $this->publishedBook($admin, self::unique('Blk'), 1000, $pdf, 0)['id'];
        $this->buyThroughSandbox($reader, $bookId);
        $this->get("/v1/books/$bookId/content", $this->h($reader))->assertOk();

        $this->block($admin, $reader->userId, $bookId, 'abuse')->assertNoContent();
        $this->get("/v1/books/$bookId/content", $this->h($reader))->assertForbidden()->assertJsonPath('code', 'ACCESS_BLOCKED');
        $access = $this->getJson("/v1/books/$bookId/access", $this->h($reader))->assertOk()->json();
        $this->assertFalse($access['owned']);
        $this->assertFalse($access['canPurchase']);
        $this->assertSame('ACCESS_BLOCKED', $access['reason']);
        $this->postJson('/v1/orders', ['bookId' => $bookId], $this->h($reader, ['Idempotency-Key' => 'k-'.uniqid()]))->assertForbidden()->assertJsonPath('code', 'ACCESS_BLOCKED');

        // the listing shows it as blocked, with the reason
        $rows = $this->getJson("/v1/admin/users/{$reader->userId}/entitlements", $this->h($admin))->assertOk()->json();
        $this->assertSame('BLOCKED', $rows[0]['status']);
        $this->assertSame('abuse', $rows[0]['reason']);

        // an automatic grant (a payment finishing late) and an admin grant both leave the block alone
        $this->postJson('/v1/admin/entitlements', ['email' => $reader->email, 'bookId' => $bookId], $this->h($admin))->assertStatus(409)->assertJsonPath('code', 'ACCESS_BLOCKED');
        app(\App\Services\Commerce\EntitlementService::class)->grant($reader->userId, $bookId, null, 'PURCHASE');
        $this->get("/v1/books/$bookId/content", $this->h($reader))->assertForbidden();

        $this->unblock($admin, $reader->userId, $bookId)->assertNoContent();
        $this->get("/v1/books/$bookId/content", $this->h($reader))->assertOk();
        $this->assertSame('ACTIVE', Entitlement::where('user_id', $reader->userId)->where('book_id', $bookId)->value('status'));
        $this->assertGreaterThan(0, DB::table('audit_log')->where('action', 'ENTITLEMENT_BLOCKED')->count());
        $this->assertGreaterThan(0, DB::table('audit_log')->where('action', 'ENTITLEMENT_UNBLOCKED')->count());
    }

    public function test_a_free_book_can_be_closed_for_one_signed_in_reader_without_touching_others(): void
    {
        $admin = $this->registerAdmin();
        $reader = $this->register();
        $other = $this->register();
        $bookId = $this->publishedBook($admin, self::unique('Free'), 0, self::samplePdf(3000), 0)['id'];
        $this->get("/v1/books/$bookId/content", $this->h($reader))->assertOk();

        $this->block($admin, $reader->userId, $bookId)->assertNoContent();
        $this->get("/v1/books/$bookId/content", $this->h($reader))->assertForbidden()->assertJsonPath('code', 'ACCESS_BLOCKED');
        $this->get("/v1/books/$bookId/content", $this->h($other))->assertOk();

        $this->unblock($admin, $reader->userId, $bookId)->assertNoContent();
        $this->get("/v1/books/$bookId/content", $this->h($reader))->assertOk();
        $this->assertSame(0, DB::table('entitlements')->where('user_id', $reader->userId)->where('book_id', $bookId)->count(), 'a block on a never-owned book leaves no row');
    }

    public function test_unblocking_a_refunded_purchase_keeps_it_revoked_and_blocking_is_idempotent(): void
    {
        $admin = $this->registerAdmin();
        $reader = $this->register();
        $bookId = $this->publishedBook($admin, self::unique('Ref'), 1000, self::samplePdf(3000), 0)['id'];
        $orderId = $this->buyThroughSandbox($reader, $bookId);
        $this->postJson("/v1/admin/orders/$orderId/refund", ['reason' => 'test'], $this->h($admin))->assertNoContent();
        $this->block($admin, $reader->userId, $bookId)->assertNoContent();
        $this->block($admin, $reader->userId, $bookId)->assertNoContent();
        $this->assertSame(1, DB::table('entitlements')->where('user_id', $reader->userId)->where('book_id', $bookId)->count());
        $this->unblock($admin, $reader->userId, $bookId)->assertNoContent();
        $this->assertSame('REVOKED', Entitlement::where('user_id', $reader->userId)->where('book_id', $bookId)->value('status'));
        $this->get("/v1/books/$bookId/content", $this->h($reader))->assertForbidden()->assertJsonPath('code', 'NOT_ENTITLED');
    }

    public function test_revoking_takes_the_book_away_but_the_reader_can_buy_it_again(): void
    {
        $admin = $this->registerAdmin();
        $reader = $this->register();
        $title = self::unique('Rebuy');
        $bookId = $this->publishedBook($admin, $title, 5000, self::samplePdf(3000), 0)['id'];
        $this->buyThroughSandbox($reader, $bookId);
        $this->get("/v1/books/$bookId/content", $this->h($reader))->assertOk();
        $this->post('/admin/login', ['email' => $admin->email, 'password' => 'admin password 123']);

        $this->get("/admin/users/{$reader->userId}")->assertOk()->assertSee('لغو تا دوباره بخرد');
        $this->post("/admin/users/{$reader->userId}/revoke", ['bookId' => $bookId, 'reason' => 'pay again'])->assertSessionHas('ok');
        $this->assertSame('REVOKED', Entitlement::where('user_id', $reader->userId)->where('book_id', $bookId)->value('status'));
        $this->get("/v1/books/$bookId/content", $this->h($reader))->assertForbidden()->assertJsonPath('code', 'NOT_ENTITLED');
        $access = $this->getJson("/v1/books/$bookId/access", $this->h($reader))->json();
        $this->assertTrue($access['canPurchase'], 'unlike a block, a revoke lets the reader buy the book again');

        $this->buyThroughSandbox($reader, $bookId); // pays again
        $this->get("/v1/books/$bookId/content", $this->h($reader))->assertOk();
        $this->assertSame('ACTIVE', Entitlement::where('user_id', $reader->userId)->where('book_id', $bookId)->value('status'));
        $this->assertSame(2, DB::table('orders')->where('user_id', $reader->userId)->where('book_id', $bookId)->where('status', 'PAID')->count());
    }

    public function test_only_admins_can_block_and_unknown_things_are_reported(): void
    {
        $admin = $this->registerAdmin();
        $reader = $this->register();
        $bookId = $this->publishedBook($admin, self::unique('Guard'), 0, self::samplePdf(2048), 0)['id'];
        $this->block($reader, $reader->userId, $bookId)->assertForbidden();
        $this->unblock($reader, $reader->userId, $bookId)->assertForbidden();
        $this->getJson("/v1/admin/users/{$reader->userId}/entitlements", $this->h($reader))->assertForbidden();
        $this->getJson("/v1/admin/books/$bookId/access", $this->h($reader))->assertForbidden();
        $this->block($admin, (string) \Illuminate\Support\Str::uuid(), $bookId)->assertNotFound();
        $this->block($admin, $reader->userId, (string) \Illuminate\Support\Str::uuid())->assertNotFound();
        $this->getJson("/v1/admin/books/$bookId/access", $this->h($admin))->assertOk()->assertJson([]);
    }

    public function test_panel_user_page_book_page_and_buttons(): void
    {
        $admin = $this->registerAdmin();
        $reader = $this->register();
        $title = self::unique('PanelBlk');
        $bookId = $this->publishedBook($admin, $title, 1000, self::samplePdf(3000), 0)['id'];
        $this->buyThroughSandbox($reader, $bookId);
        $this->post('/admin/login', ['email' => $admin->email, 'password' => 'admin password 123']);

        $this->get('/admin/users')->assertOk()->assertSee('کتاب‌ها و دسترسی');
        $this->get("/admin/users/{$reader->userId}")->assertOk()->assertSee($title)->assertSee('بستن دسترسی')->assertSee('دسترسی دارد');
        $this->get("/admin/books/$bookId/edit")->assertOk()->assertSee('کاربران این کتاب')->assertSee($reader->email);

        $this->post("/admin/users/{$reader->userId}/block", ['bookId' => $bookId, 'reason' => 'test'])->assertSessionHas('ok');
        $this->get("/v1/books/$bookId/content", $this->h($reader))->assertForbidden();
        $this->get("/admin/users/{$reader->userId}")->assertOk()->assertSee('بسته‌شده توسط مدیر')->assertSee('باز کردن دسترسی');
        $this->get("/admin/books/$bookId/edit")->assertOk()->assertSee('باز کردن دسترسی');
        $this->post("/admin/users/{$reader->userId}/grant", ['bookId' => $bookId])->assertSessionHas('error');

        $this->post("/admin/users/{$reader->userId}/unblock", ['bookId' => $bookId])->assertSessionHas('ok');
        $this->get("/v1/books/$bookId/content", $this->h($reader))->assertOk();

        // a book the reader never had can be closed for them (free books included) from their page
        $free = $this->publishedBook($admin, self::unique('PanelFree'), 0, self::samplePdf(2500), 0)['id'];
        $this->post("/admin/users/{$reader->userId}/block", ['bookId' => $free])->assertSessionHas('ok');
        $this->get("/v1/books/$free/content", $this->h($reader))->assertForbidden();
        $this->post("/admin/users/{$reader->userId}/grant", ['bookId' => $bookId])->assertSessionHas('ok');
        $this->get('/admin/users/'.\Illuminate\Support\Str::uuid())->assertRedirect()->assertSessionHas('error');
    }
}
