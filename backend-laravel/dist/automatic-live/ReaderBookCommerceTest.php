<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Services\Accounting\AccountingService;
use App\Services\Commerce\PremiumService;
use App\Services\Commerce\Payment\SepGateway;
use App\Services\Developer\DeveloperTokenService;
use App\Services\Settings\AppSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ReaderBookCommerceTest extends TestCase
{
    public function test_sep_rejects_a_mismatched_amount_and_credits_the_author_once(): void
    {
        $admin = $this->registerAdmin();
        $author = $this->register();
        $buyer = $this->register();
        $book = $this->publishedBook($admin, 'SEP reader book', 'FREE', self::samplePdf(200), 0)['id'];
        DB::table('books')->where('id', $book)->update(['user_publisher_id' => $author->userId, 'price_amount' => 100000]);
        AppSettings::saveSep($admin->userId, true, 1234, 20);
        $reservation = null;
        $verifiedAmount = 99999;
        Http::preventStrayRequests();
        Http::fake([
            SepGateway::CHECKOUT => function ($request) use (&$reservation) {
                $this->assertSame(100000, $request['Amount']);
                $reservation = $request['ResNum'];

                return Http::response(['status' => 1, 'token' => str_repeat('a', 32)]);
            },
            'sep.shaparak.ir/verifyTxnRandomSessionkey/ipg/VerifyTransaction' => function ($request) use (&$verifiedAmount) {
                return Http::response(['Success' => true, 'ResultCode' => 0, 'TransactionDetail' => [
                    'RefNum' => $request['RefNum'], 'TerminalNumber' => 1234,
                    'OrginalAmount' => $verifiedAmount, 'AffectiveAmount' => $verifiedAmount,
                ]]);
            },
        ]);
        $order = $this->postJson('/v1/orders', ['bookId' => $book], $this->h($buyer))->assertCreated()->json('id');
        $this->postJson("/v1/orders/$order/pay", [], $this->h($buyer))->assertOk()->assertJsonPath('provider', 'SEP');
        $params = ['MID' => '17527253', 'ResNum' => $reservation, 'State' => 'OK', 'Status' => '2', 'RefNum' => 'book-ref/1'];
        $this->post('/v1/premium/sep/return', $params)->assertOk();
        $this->getJson("/v1/orders/$order", $this->h($buyer))->assertJsonPath('status', 'PENDING');
        $this->assertSame(0, app(AccountingService::class)->balance($author->userId));
        $verifiedAmount = 100000;
        $this->post('/v1/premium/sep/return', $params)->assertOk();
        $this->post('/v1/premium/sep/return', $params)->assertOk();
        $this->getJson("/v1/orders/$order", $this->h($buyer))->assertJsonPath('status', 'PAID');
        $this->assertSame(70000, app(AccountingService::class)->balance($author->userId));
        $this->assertDatabaseCount('sep_payment_receipts', 1);
        $this->assertDatabaseCount('journal_entries', 1);
    }

    public function test_a_gold_reader_pays_the_list_price_once_and_the_author_sees_the_transfer_receipt(): void
    {
        $admin = $this->registerAdmin();
        $author = $this->register();
        $buyer = $this->register();
        $this->businessOn($author);
        app(PremiumService::class)->grant($admin->userId, null, $buyer->userId, 30, null);
        Category::create(['slug' => 'reader-fiction', 'name_fa' => 'داستان', 'name_en' => 'Fiction']);
        $pdf = self::samplePdf(200);
        $book = $this->post('/v1/me/published-books', [
            'title' => 'Reader release', 'author' => 'Writer', 'rights' => '1',
            'description' => 'A newly published story', 'priceToman' => 10000, 'genre' => 'reader-fiction',
            'file' => self::file('book.pdf', $pdf), 'cover' => self::file('cover.png', self::samplePng()),
        ], $this->h($author, ['Accept' => 'application/json']))->assertCreated()->json('id');

        $this->getJson('/v1/books?category=reader-fiction')->assertOk()->assertJsonPath('items.0.id', $book)
            ->assertJsonPath('items.0.access', 'PAID')->assertJsonPath('items.0.price.amount', 100000);
        $this->getJson("/v1/books/$book", $this->h($buyer))->assertOk()->assertJsonMissingPath('pdfSha256');
        $this->getJson("/v1/books/$book/access", $this->h($buyer))->assertOk()
            ->assertJsonPath('canPurchase', true)->assertJsonPath('owned', false);
        $this->getJson("/v1/books/$book/content", $this->h($buyer))->assertForbidden();
        $this->getJson("/v1/books/$book/content")->assertUnauthorized();
        $regular = $this->register();
        $this->getJson("/v1/books/$book/access", $this->h($regular))->assertJsonPath('canPurchase', true);
        $this->getJson("/v1/books/$book/access", $this->h($author))->assertJsonPath('canPurchase', false);
        $this->patchJson("/v1/me/published-books/$book", [
            'title' => 'Changed by another reader', 'description' => 'New text', 'priceToman' => 1000, 'genre' => 'reader-fiction',
        ], $this->h($regular))->assertNotFound();

        $studio = ['Authorization' => 'Bearer '.app(DeveloperTokenService::class)->create($admin->userId, 'poster worker', null)['token']];
        $this->getJson('/v1/publish/studio-reader-posters', $studio)->assertOk()->assertJsonPath('books.0.id', $book);
        $poster = ['file' => self::file('poster.png', self::samplePng()), 'title' => 'Reader release', 'version' => 1];
        $this->post("/v1/publish/studio-reader-posters/$book", $poster, $studio)->assertOk()->assertJsonPath('status', 'PUBLISHED');
        $this->getJson('/v1/publish/studio-reader-posters', $studio)->assertOk()->assertJsonCount(0, 'books');

        $order = $this->postJson('/v1/orders', ['bookId' => $book, 'amount' => 1], $this->h($buyer))
            ->assertCreated()->assertJsonPath('price.amount', 100000)->json('id');
        $payment = $this->postJson("/v1/orders/$order/pay", [], $this->h($buyer))->assertOk()->json('paymentUrl');
        $reference = basename(parse_url($payment, PHP_URL_PATH));
        $callback = $this->post("/v1/payments/sandbox/pay/$reference/complete", ['result' => 'pay'])
            ->assertStatus(303)->headers->get('Location');
        $this->get($callback)->assertOk();
        $this->get($callback)->assertOk();
        $this->getJson("/v1/orders/$order", $this->h($buyer))->assertOk()->assertJsonPath('status', 'PAID');
        $this->assertSame($pdf, $this->bodyOf($this->get("/v1/books/$book/content", $this->h($buyer))->assertOk()));
        $this->assertSame(70000, app(AccountingService::class)->balance($author->userId));
        $this->assertDatabaseHas('journal_lines', ['account' => 'REVENUE_BOOKS', 'credit' => 30000]);
        $this->assertDatabaseCount('journal_entries', 1);

        $this->post('/admin/login', ['email' => $admin->email, 'password' => 'admin password 123']);
        $this->post(route('panel.accounting.payout'), [
            'userId' => $author->userId, 'amount' => 70000, 'note' => 'transfer-123',
            'receipt' => self::file('receipt.png', self::samplePng()),
        ])->assertSessionHas('ok');
        $receiptId = DB::table('creator_payout_receipts')->value('entry_id');
        $this->assertSame(0, app(AccountingService::class)->balance($author->userId));
        $this->withSession(['creator_id' => $buyer->userId])->get(route('dashboard.payouts.receipt', $receiptId))->assertNotFound();
        $this->withSession(['creator_id' => $author->userId])->get(route('dashboard.payouts.receipt', $receiptId))->assertOk();
        $this->get(route('dashboard.books'))->assertOk()->assertSee('Reader release');
    }
}

