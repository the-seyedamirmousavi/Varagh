<?php

namespace Tests\Feature;

use App\Services\Accounting\AccountingService;
use App\Services\Commerce\PremiumService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Session;
use Tests\TestCase;

/**
 * The listening ledger and the books: every minute is recorded, gold members' minutes on gold recordings are the
 * "views" that pay, and closing a month splits each paying member's money half to Varagh, half to the creators they
 * listened to (a member who paid in dollars weighs more).
 */
class AccountingTest extends TestCase
{
    private function goldWork(Session $creator, string $title, string $access = 'GOLD'): array
    {
        $this->businessOn($creator);
        $id = $this->postJson('/v1/voices', ['title' => $title, 'category' => 'story', 'rights' => 'OWN', 'access' => $access], $this->h($creator))->json('id');
        $this->post("/v1/voices/{$id}/chapters", ['title' => 'یک', 'durationMs' => 3_600_000, 'file' => self::file('a.mp3', self::sampleMp3(4000))],
            $this->h($creator, ['Accept' => 'application/json']))->assertCreated();
        $this->postJson("/v1/voices/{$id}/publish", ['rightsConfirmed' => true], $this->h($creator))->assertOk();

        return ['id' => $id, 'chapter' => $this->getJson("/v1/voices/{$id}", $this->h($creator))->json('chapters.0.id')];
    }

    /** Listens for [$minutes] (reported ten minutes at a time, as the app does). */
    private function listen(Session $who, array $work, int $minutes, string $install): void
    {
        for ($done = 0; $done < $minutes; $done += 10) {
            $ms = min(10, $minutes - $done) * 60_000;
            $this->postJson("/v1/voices/{$work['id']}/listen", ['chapterId' => $work['chapter'], 'positionMs' => ($done * 60_000) + $ms, 'listenedMs' => $ms],
                $this->h($who, ['X-Install-Id' => $install]))->assertNoContent();
        }
    }

    /** Buys a 30-day plan at the sandbox gateway, signed in and on [$install]. */
    private function buyGold(Session $who, string $install, string $planId, string $method): void
    {
        $started = $this->postJson('/v1/premium/purchase', ['planId' => $planId, 'method' => $method], $this->h($who, ['X-Install-Id' => $install]))->assertOk()->json();
        $reference = basename(parse_url($started['paymentUrl'], PHP_URL_PATH));
        $location = $this->post("/v1/payments/sandbox/pay/{$reference}/complete", ['result' => 'pay'])->assertStatus(303)->headers->get('Location');
        $this->get(parse_url($location, PHP_URL_PATH).'?'.parse_url($location, PHP_URL_QUERY))->assertOk();
    }

    public function test_every_minute_is_recorded_and_gold_minutes_on_gold_work_are_paid(): void
    {
        $creator = $this->register();
        $reader = $this->register();
        $gold = $this->goldWork($creator, 'طلایی');
        $free = $this->goldWork($creator, 'رایگان', 'FREE');
        $this->listen($reader, $free, 5, '3f2b6c1e-0000-4000-8000-0000000000a1');
        $this->listen($creator, $gold, 3, '3f2b6c1e-0000-4000-8000-0000000000a2'); // the creator: recorded, never paid

        app(PremiumService::class)->grant($this->registerAdmin()->userId, null, $reader->userId, 30, null);
        $this->listen($reader, $gold, 12, '3f2b6c1e-0000-4000-8000-0000000000a1');
        $this->listen($reader, $free, 2, '3f2b6c1e-0000-4000-8000-0000000000a1'); // free work: a view, not paid

        $rows = DB::table('listening_minutes')->where('user_id', $reader->userId)->get();
        $this->assertSame(12 * 60_000, (int) $rows->where('target_id', $gold['id'])->where('paid', true)->sum('ms'));
        $this->assertSame(7 * 60_000, (int) $rows->where('target_id', $free['id'])->sum('ms'));
        $this->assertSame(0, (int) $rows->where('target_id', $free['id'])->where('paid', true)->sum('ms'));
        $this->assertSame(0, (int) DB::table('listening_minutes')->where('user_id', $creator->userId)->where('paid', true)->count());
        $this->assertSame($creator->userId, $rows->firstWhere('target_id', $gold['id'])->creator_id);

        // reading sessions and the store's audiobooks land in the same ledger
        $admin = $this->registerAdmin();
        $book = $this->publishedBook($admin, self::unique('Audio'), 'GOLD', null, 1);
        $start = Carbon::now()->subMinutes(20)->getTimestampMs();
        $this->postJson('/v1/sessions', [['bookId' => $book['id'], 'startedAt' => $start, 'endedAt' => $start + 15 * 60_000, 'pagesRead' => 9]], $this->h($reader))->assertNoContent();
        $track = $this->getJson("/v1/books/{$book['id']}/audio", $this->h($reader))->json('tracks.0.id');
        $this->putJson("/v1/books/{$book['id']}/audio/progress", ['trackId' => $track, 'positionMs' => 40_000, 'listenedMs' => 40_000], $this->h($reader))->assertOk();
        $this->assertSame(15 * 60_000, (int) DB::table('listening_minutes')->where('user_id', $reader->userId)->where('kind', 'READ')->where('paid', true)->sum('ms'));
        $audio = DB::table('listening_minutes')->where('user_id', $reader->userId)->where('target_type', 'BOOK')->where('kind', 'LISTEN')->first();
        $this->assertSame([40_000, true], [(int) $audio->ms, (bool) $audio->paid]); // a gold member on a gold book of the store: a gold view

        // the creator sees this month's gold minutes
        $earnings = $this->getJson('/v1/me/earnings', $this->h($creator))->assertOk()->json();
        $this->assertSame([12, 1], [$earnings['thisMonth']['goldMinutes'], $earnings['thisMonth']['goldListeners']]);
        $this->assertArrayNotHasKey('sharePercent', $earnings); // creators are told what they earn, not how it is split
        $this->assertSame(['amount' => 0, 'currency' => 'IRR'], $earnings['balance']);
    }

    public function test_closing_a_month_splits_each_members_money_between_varagh_and_the_creators_they_heard(): void
    {
        config([
            'varagh.premium.purchase_enabled' => true, 'varagh.payment.sandbox.enabled' => true, 'varagh.payment.default_provider' => 'SANDBOX',
            'varagh.payment.crypto_sandbox.enabled' => true, 'varagh.region.irr_per_usd' => 1_000_000,
        ]);
        Carbon::setTestNow(Carbon::parse('2026-11-01 00:00', 'Asia/Tehran'));
        $plan = app(PremiumService::class)->createPlan($this->registerAdmin()->userId, 'یک‌ماهه', 30, 3_000_000, 1000); // or $10
        $sara = $this->register();
        $omid = $this->register();
        $card = $this->register();
        $crypto = $this->register();
        $gifted = $this->register();
        [$p1, $p2, $p3] = ['3f2b6c1e-0000-4000-8000-0000000000b1', '3f2b6c1e-0000-4000-8000-0000000000b2', '3f2b6c1e-0000-4000-8000-0000000000b3'];
        $this->buyGold($card, $p1, $plan->id, 'CARD');      // 3,000,000 rials
        $this->buyGold($crypto, $p2, $plan->id, 'CRYPTO');  // $10 = 10,000,000 rials: weighs more
        app(PremiumService::class)->grant($this->registerAdmin()->userId, null, $gifted->userId, 30, null); // paid nothing

        Carbon::setTestNow(Carbon::parse('2026-11-10 12:00', 'Asia/Tehran'));
        $a = $this->goldWork($sara, 'شازده کوچولو');
        $b = $this->goldWork($omid, 'بوف کور');
        $this->listen($card, $a, 30, $p1);
        $this->listen($card, $b, 10, $p1);
        $this->listen($crypto, $a, 10, $p2);
        $this->listen($gifted, $b, 60, $p3);

        $preview = app(AccountingService::class)->compute('2026-11');
        $this->assertSame(13_000_000, $preview['recognized']);
        $this->assertSame(2, $preview['members']);
        $this->assertSame(1_125_000 + 5_000_000, $preview['creators'][$sara->userId]['amount']); // half of 3M × 30/40, and half of 10M
        $this->assertSame(375_000, $preview['creators'][$omid->userId]['amount']);                 // half of 3M × 10/40 (the gift paid nothing)
        $this->assertSame(1_500_000 + 5_000_000, $preview['varagh']);
        $this->expectsClosedOnlyAfterTheMonth();

        // a few days after the month: it closes by itself, once
        Carbon::setTestNow(Carbon::parse('2026-12-04 09:00', 'Asia/Tehran'));
        app(AccountingService::class)->closePastMonths();
        app(AccountingService::class)->closePastMonths();
        $this->assertSame(1, DB::table('settlements')->count());
        $this->assertSame(1, DB::table('journal_entries')->where('kind', 'MONTH_CLOSE')->count());
        $accounts = app(AccountingService::class);
        $this->assertSame(6_125_000, $accounts->balance($sara->userId));
        $this->assertSame(375_000, $accounts->balance($omid->userId));
        $this->assertSame(0, (int) DB::table('journal_lines')->sum('debit') - (int) DB::table('journal_lines')->sum('credit'));
        $trial = collect($accounts->trialBalance())->keyBy('account');
        $this->assertSame([3_000_000, 10_000_000], [$trial['CASH_IRR']['debit'], $trial['CASH_USD']['debit']]);
        $this->assertSame(6_500_000, $trial['REVENUE_PREMIUM']['credit']);
        $this->assertSame(0, $trial['DEFERRED_PREMIUM']['credit'] - $trial['DEFERRED_PREMIUM']['debit']); // all 30 days lived
        $this->assertSame('USD', DB::table('journal_entries')->where('kind', 'PREMIUM_SALE')->where('original_amount', 1000)->value('currency'));

        // the panel shows it and pays a creator out
        $admin = $this->registerAdmin();
        $this->post('/admin/login', ['email' => $admin->email, 'password' => 'admin password 123']);
        $this->get(route('panel.accounting', ['month' => '2026-11']))->assertOk()->assertSee('بسته شده')->assertSee('۶,۱۲۵,۰۰۰');
        $this->post(route('panel.accounting.close'), ['month' => '2026-11'])->assertSessionHas('error'); // already closed
        $this->post(route('panel.accounting.payout'), ['userId' => $sara->userId, 'amount' => 7_000_000,
            'note' => 'رد شده', 'receipt' => self::file('receipt.png', self::samplePng())])->assertSessionHas('error');
        $this->post(route('panel.accounting.payout'), ['userId' => $sara->userId, 'amount' => 1_000_000,
            'note' => 'کارت به کارت ۱۲۳', 'receipt' => self::file('receipt.png', self::samplePng())])->assertSessionHas('ok');
        $earnings = $accounts->earnings($sara->userId);
        $this->assertSame([5_125_000, 1_000_000], [$earnings['balance']['amount'], $earnings['paidOut']['amount']]);
        $this->assertSame(['2026-11', 6_125_000, 40, 2], [$earnings['months'][0]['month'], $earnings['months'][0]['amount']['amount'], $earnings['months'][0]['goldMinutes'], $earnings['months'][0]['goldListeners']]);
    }

    private function expectsClosedOnlyAfterTheMonth(): void
    {
        try {
            app(AccountingService::class)->close('2026-11');
            $this->fail('A running month must not close');
        } catch (\App\Support\ApiException $e) {
            $this->assertSame('MONTH_NOT_OVER', $e->errorCode);
        }
    }
}
