<?php

namespace Tests\Feature;

use App\Services\Commerce\PremiumService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Session;
use Tests\TestCase;

/**
 * Books are not sold: each book, audiobook or podcast of the store is free for everyone or for gold members only,
 * and every minute a gold member spends on a gold one is recorded as a gold view.
 */
class BookAccessTest extends TestCase
{
    private function gold(Session $admin, Session $who): void
    {
        app(PremiumService::class)->grant($admin->userId, null, $who->userId, 30, null);
    }

    public function test_a_free_book_is_open_to_everyone_and_a_gold_book_to_gold_members_only(): void
    {
        config(['varagh.auth.login_required' => false]);
        $admin = $this->registerAdmin();
        $reader = $this->register();
        $member = $this->register();
        $this->gold($admin, $member);
        $free = $this->publishedBook($admin, self::unique('Free'), 'FREE', self::samplePdf(2000), 0)['id'];
        $gold = $this->publishedBook($admin, self::unique('Gold'), 'GOLD', self::samplePdf(2100), 0)['id'];

        // the store says who may read each one, and never a price to pay
        $detail = $this->getJson("/v1/books/$gold")->assertOk()->json();
        $this->assertSame('GOLD', $detail['access']);
        $this->assertSame(0, $detail['price']['amount']);
        $this->assertArrayNotHasKey('originalPrice', $detail);
        $this->assertSame('FREE', $this->getJson("/v1/books/$free")->json('access'));
        // the file's checksum (to verify a download) goes to whoever may read it
        $this->assertNotNull($this->getJson("/v1/books/$free")->json('pdfSha256'));
        $this->assertNull($detail['pdfSha256'] ?? null);
        $this->assertNull($this->getJson("/v1/books/$gold", $this->h($reader))->json('pdfSha256'));
        $this->assertNotNull($this->getJson("/v1/books/$gold", $this->h($member))->json('pdfSha256'));

        $this->get("/v1/books/$free/content")->assertOk();
        $this->get("/v1/books/$free/content", $this->h($reader))->assertOk();
        $this->get("/v1/books/$gold/content")->assertUnauthorized(); // sign in first
        $this->get("/v1/books/$gold/content", $this->h($reader))->assertForbidden()->assertJsonPath('code', 'GOLD_ONLY');
        $this->get("/v1/books/$gold/content", $this->h($member))->assertOk();

        $access = $this->getJson("/v1/books/$gold/access", $this->h($reader))->assertOk()->json();
        $this->assertSame([false, 'GOLD', 'GOLD_ONLY', false], [$access['owned'], $access['access'], $access['reason'], $access['canPurchase']]);
        $this->assertTrue($this->getJson("/v1/books/$gold/access", $this->h($member))->json('owned'));
        $this->assertTrue($this->getJson("/v1/books/$free/access", $this->h($reader))->json('owned'));

        // a gift (or a book bought before prices went away) stays open without gold
        $this->giveBook($reader, $gold);
        $this->get("/v1/books/$gold/content", $this->h($reader))->assertOk();

        // when the membership ends, the gold book closes again
        DB::table('premium_subscriptions')->where('user_id', $member->userId)->update(['ends_at' => Carbon::now()->subMinute()]);
        $this->get("/v1/books/$gold/content", $this->h($member))->assertForbidden()->assertJsonPath('code', 'GOLD_ONLY');
    }

    public function test_catalog_gold_books_are_not_sold_separately(): void
    {
        $admin = $this->registerAdmin();
        $reader = $this->register();
        $gold = $this->publishedBook($admin, self::unique('Gold'), 'GOLD', self::samplePdf(2000), 0)['id'];
        $this->postJson('/v1/orders', ['bookId' => $gold], $this->h($reader, ['Idempotency-Key' => 'k-'.uniqid()]))
            ->assertConflict()->assertJsonPath('code', 'NOT_PURCHASABLE');
        $this->assertSame(0, DB::table('orders')->count());
        $this->getJson('/v1/books?sort=price_asc')->assertOk(); // an older app asking for a price order still gets the list
        $this->postJson('/v1/admin/books', ['title' => self::unique('Bad'), 'access' => 'PAID'], $this->h($admin))->assertStatus(422);
    }

    public function test_gold_views_are_recorded_for_reading_and_listening_on_gold_books(): void
    {
        $admin = $this->registerAdmin();
        $member = $this->register();
        $reader = $this->register();
        $this->gold($admin, $member);
        $gold = $this->publishedBook($admin, self::unique('GoldAudio'), 'GOLD', self::samplePdf(2000), 1)['id'];
        $free = $this->publishedBook($admin, self::unique('FreeAudio'), 'FREE', self::samplePdf(2100), 1)['id'];

        $read = function (Session $who, string $book, int $minutes) {
            $start = Carbon::now()->subMinutes($minutes + 5)->getTimestampMs();
            $this->postJson('/v1/sessions', [['bookId' => $book, 'startedAt' => $start, 'endedAt' => $start + $minutes * 60_000, 'pagesRead' => 3]], $this->h($who))->assertNoContent();
        };
        $listen = function (Session $who, string $book, int $ms) {
            $track = $this->getJson("/v1/books/$book/audio", $this->h($who))->assertOk()->json('tracks.0.id');
            $this->putJson("/v1/books/$book/audio/progress", ['trackId' => $track, 'positionMs' => $ms, 'listenedMs' => $ms], $this->h($who))->assertOk();
        };
        $read($member, $gold, 20);
        $listen($member, $gold, 45_000);
        $read($member, $free, 7);   // a minute, not a gold view: the book is free
        $listen($member, $free, 30_000);
        $read($reader, $free, 9);   // not a member

        $paid = fn (string $who, string $book, string $kind) => (int) DB::table('listening_minutes')
            ->where('user_id', $who)->where('target_id', $book)->where('kind', $kind)->where('paid', true)->sum('ms');
        $this->assertSame(20 * 60_000, $paid($member->userId, $gold, 'READ'));
        $this->assertSame(45_000, $paid($member->userId, $gold, 'LISTEN'));
        $this->assertSame(0, $paid($member->userId, $free, 'READ') + $paid($member->userId, $free, 'LISTEN'));
        $this->assertSame(9 * 60_000, (int) DB::table('listening_minutes')->where('user_id', $reader->userId)->sum('ms'));
        $this->assertSame(0, (int) DB::table('listening_minutes')->where('user_id', $reader->userId)->where('paid', true)->count());
        $row = DB::table('listening_minutes')->where('user_id', $member->userId)->where('target_id', $gold)->first();
        $this->assertSame(['BOOK', true], [$row->target_type, (bool) $row->gold]);

        // the panel and the developer tools read the same gold views
        $views = \App\Mcp\VaraghTools::goldViews(Carbon::now(\App\Support\LocalTime::zone())->format('Y-m'), 10);
        $this->assertSame([$gold], array_column($views, 'id'));
        $this->assertSame(20, $views[0]['goldMinutes']);
    }
}
