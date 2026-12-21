<?php

namespace Tests\Feature;

use App\Models\PremiumPlan;
use App\Services\Accounting\AccountingService;
use App\Services\Commerce\PremiumService;
use App\Services\Settings\RevenueSettings;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Session;
use Tests\TestCase;

/**
 * «مدل درآمد»: the panel's numbers are in force at once, and each rule does what it says — the common fund for
 * members who hardly used the app, the cap per creator, the support in the first months, invitations, the price kept
 * by members who renew in time, and the conditions for gold recordings.
 */
class RevenueTest extends TestCase
{
    private function login(): Session
    {
        $admin = $this->registerAdmin();
        $this->post('/admin/login', ['email' => $admin->email, 'password' => 'admin password 123']);

        return $admin;
    }

    private function work(Session $creator, string $title, string $access = 'GOLD'): array
    {
        $this->businessOn($creator);
        $id = $this->postJson('/v1/voices', ['title' => $title, 'category' => 'story', 'rights' => 'OWN', 'access' => $access], $this->h($creator))->assertCreated()->json('id');
        $this->post("/v1/voices/{$id}/chapters", ['title' => 'یک', 'durationMs' => 3_600_000, 'file' => self::file('a.mp3', self::sampleMp3(4000))],
            $this->h($creator, ['Accept' => 'application/json']))->assertCreated();
        $this->postJson("/v1/voices/{$id}/publish", [], $this->h($creator))->assertOk();

        return ['id' => $id, 'chapter' => $this->getJson("/v1/voices/{$id}", $this->h($creator))->json('chapters.0.id')];
    }

    private function listen(Session $who, array $work, int $minutes, string $install): void
    {
        for ($done = 0; $done < $minutes; $done += 10) {
            $ms = min(10, $minutes - $done) * 60_000;
            $this->postJson("/v1/voices/{$work['id']}/listen", ['chapterId' => $work['chapter'], 'positionMs' => ($done * 60_000) + $ms, 'listenedMs' => $ms],
                $this->h($who, ['X-Install-Id' => $install]))->assertNoContent();
        }
    }

    private function buy(Session $who, string $install, string $planId): void
    {
        $started = $this->postJson('/v1/premium/purchase', ['planId' => $planId, 'method' => 'CARD'], $this->h($who, ['X-Install-Id' => $install]))->assertOk()->json();
        $reference = basename(parse_url($started['paymentUrl'], PHP_URL_PATH));
        $location = $this->post("/v1/payments/sandbox/pay/{$reference}/complete", ['result' => 'pay'])->assertStatus(303)->headers->get('Location');
        $this->get(parse_url($location, PHP_URL_PATH).'?'.parse_url($location, PHP_URL_QUERY))->assertOk();
    }

    private function sandbox(): void
    {
        config(['varagh.premium.purchase_enabled' => true, 'varagh.payment.sandbox.enabled' => true, 'varagh.payment.default_provider' => 'SANDBOX']);
    }

    public function test_the_common_fund_the_cap_and_the_support_of_the_first_months(): void
    {
        $this->sandbox();
        config(['varagh.accounting.creator_share_percent' => 40, 'varagh.accounting.low_usage_minutes' => 30, 'varagh.accounting.max_creator_share_percent' => 60]);
        Carbon::setTestNow(Carbon::parse('2026-11-01 00:00', 'Asia/Tehran'));
        $plan = app(PremiumService::class)->createPlan($this->registerAdmin()->userId, 'یک‌ماهه', 30, 3_000_000);
        [$sara, $omid, $heavy, $light] = [$this->register(), $this->register(), $this->register(), $this->register()];
        $this->buy($heavy, '3f2b6c1e-0000-4000-8000-0000000000c1', $plan->id);
        $this->buy($light, '3f2b6c1e-0000-4000-8000-0000000000c2', $plan->id);
        Carbon::setTestNow(Carbon::parse('2026-11-10 12:00', 'Asia/Tehran'));
        $a = $this->work($sara, 'الف');
        $b = $this->work($omid, 'ب');
        $this->listen($heavy, $a, 40, '3f2b6c1e-0000-4000-8000-0000000000c1'); // all of it on Sara: capped at 60%
        $this->listen($light, $b, 10, '3f2b6c1e-0000-4000-8000-0000000000c2'); // under 30 minutes: to the common fund

        $r = app(AccountingService::class)->compute('2026-11');
        // each member: 3M; creators' part 1.2M. Heavy: Sara 60% = 720k, 480k to the common fund. Light: 1.2M to the fund.
        // The fund (1.68M) by gold minutes in the month: Sara 40, Omid 10.
        $this->assertSame(720_000 + 1_344_000, $r['creators'][$sara->userId]['amount']);
        $this->assertSame(336_000, $r['creators'][$omid->userId]['amount']);
        $this->assertSame(1_680_000, $r['common']);
        $this->assertSame(0, $r['support']);
        $this->assertSame(6_000_000 - 2_400_000, $r['varagh']);

        // the first months: the creators' fund is at least 3M toman's worth here; Varagh adds the rest, at most 500k toman each
        config(['varagh.accounting.support_months' => 6, 'varagh.accounting.support_min_fund' => 30_000_000, 'varagh.accounting.support_max_per_creator' => 5_000_000]);
        $r = app(AccountingService::class)->compute('2026-11');
        // missing 27.6M by minutes: Sara 22.08M → capped 5M, Omid 5.52M → capped 5M
        $this->assertSame(10_000_000, $r['support']);
        $this->assertSame(3_600_000 - 10_000_000, $r['varagh']);
        Carbon::setTestNow(Carbon::parse('2026-12-05 09:00', 'Asia/Tehran'));
        app(AccountingService::class)->closePastMonths();
        $this->assertSame(0, (int) DB::table('journal_lines')->sum('debit') - (int) DB::table('journal_lines')->sum('credit'));
        $this->assertSame(10_000_000, (int) DB::table('journal_lines')->where('account', 'CREATOR_SUPPORT')->sum('debit'));
        $this->assertSame(720_000 + 1_344_000 + 5_000_000, app(AccountingService::class)->balance($sara->userId));
        // the seventh month after the first that paid creators: no support
        config(['varagh.accounting.support_start_month' => '2026-05']);
        $this->assertSame(0, app(AccountingService::class)->compute('2026-11')['support']);
    }

    public function test_settle_day_decides_when_a_month_closes(): void
    {
        $this->sandbox();
        config(['varagh.accounting.settle_day' => 5]);
        Carbon::setTestNow(Carbon::parse('2026-11-02 10:00', 'Asia/Tehran'));
        $plan = app(PremiumService::class)->createPlan($this->registerAdmin()->userId, 'یک‌ماهه', 30, 3_000_000);
        $this->buy($this->register(), '3f2b6c1e-0000-4000-8000-0000000000c3', $plan->id);
        Carbon::setTestNow(Carbon::parse('2026-12-04 10:00', 'Asia/Tehran'));
        app(AccountingService::class)->closePastMonths();
        $this->assertSame(0, DB::table('settlements')->count());
        Carbon::setTestNow(Carbon::parse('2026-12-05 00:30', 'Asia/Tehran'));
        app(AccountingService::class)->closePastMonths();
        $this->assertSame(1, DB::table('settlements')->count());
    }

    public function test_invitations_welcome_gold_two_days_the_lifetime_limit_and_paying_friends(): void
    {
        config(['varagh.referral.every' => 1, 'varagh.referral.reward_days' => 7, 'varagh.referral.invitee_days' => 7, 'varagh.referral.min_minutes' => 10,
            'varagh.referral.min_days' => 2, 'varagh.referral.max_reward_days' => 10]);
        $inviter = $this->register();
        $code = $this->getJson('/v1/me/referral', $this->h($inviter))->json('code');
        $work = $this->work($this->register(), 'رایگان', 'FREE');
        $friend = fn () => $this->register();
        $f1 = $friend();
        $this->postJson('/v1/me/referral/redeem', ['code' => $code], $this->h($f1, ['X-Install-Id' => '3f2b6c1e-0000-4000-8000-0000000000d1']))->assertOk();
        $this->assertTrue($this->getJson('/v1/premium', $this->h($f1))->json('status.active')); // the friend's welcome gold
        Carbon::setTestNow(Carbon::now()->startOfDay()->addHours(10));
        $this->listen($f1, $work, 10, '3f2b6c1e-0000-4000-8000-0000000000d1');
        $this->assertSame(0, DB::table('referral_rewards')->count()); // one day is not enough
        Carbon::setTestNow(Carbon::now()->addDay());
        $this->listen($f1, $work, 1, '3f2b6c1e-0000-4000-8000-0000000000d1');
        $this->assertSame(7, (int) DB::table('referral_rewards')->value('days'));

        // the second friend would give 7 more, but only 3 are left of the 10
        $f2 = $friend();
        $this->postJson('/v1/me/referral/redeem', ['code' => $code], $this->h($f2, ['X-Install-Id' => '3f2b6c1e-0000-4000-8000-0000000000d2']))->assertOk();
        $this->listen($f2, $work, 10, '3f2b6c1e-0000-4000-8000-0000000000d2');
        Carbon::setTestNow(Carbon::now()->addDay());
        $this->listen($f2, $work, 1, '3f2b6c1e-0000-4000-8000-0000000000d2');
        $this->assertSame([7, 3], DB::table('referral_rewards')->orderBy('batch')->pluck('days')->map(fn ($d) => (int) $d)->all());
        $this->assertSame(10, $this->getJson('/v1/me/referral', $this->h($inviter))->json('rewardDaysGiven'));

        // once there are enough paying members, only a friend who buys counts
        $this->sandbox();
        config(['varagh.referral.max_reward_days' => 0, 'varagh.referral.paid_after_members' => 1, 'varagh.referral.paid_reward_days' => 30]);
        $plan = app(PremiumService::class)->createPlan($this->registerAdmin()->userId, 'یک‌ماهه', 30, 3_000_000);
        $this->buy($this->register(), '3f2b6c1e-0000-4000-8000-0000000000d9', $plan->id);
        $f3 = $friend();
        $this->postJson('/v1/me/referral/redeem', ['code' => $code], $this->h($f3, ['X-Install-Id' => '3f2b6c1e-0000-4000-8000-0000000000d3']))->assertOk();
        $this->assertTrue($this->getJson('/v1/me/referral', $this->h($inviter))->json('whenFriendBuys'));
        $this->listen($f3, $work, 10, '3f2b6c1e-0000-4000-8000-0000000000d3');
        Carbon::setTestNow(Carbon::now()->addDay());
        $this->listen($f3, $work, 10, '3f2b6c1e-0000-4000-8000-0000000000d3');
        $this->assertSame(2, DB::table('referral_rewards')->count());
        $this->buy($f3, '3f2b6c1e-0000-4000-8000-0000000000d3', $plan->id);
        $this->assertSame(30, (int) DB::table('referral_rewards')->where('batch', 3)->value('days'));
    }

    public function test_a_member_who_renews_in_time_keeps_their_price_and_the_yearly_plan_is_the_default(): void
    {
        $this->sandbox();
        config(['varagh.premium.price_lock' => true, 'varagh.premium.default_plan_days' => 365]);
        $admin = $this->registerAdmin();
        $monthly = app(PremiumService::class)->createPlan($admin->userId, 'یک‌ماهه', 30, 990_000);
        app(PremiumService::class)->createPlan($admin->userId, 'یک‌ساله', 365, 6_900_000);
        $ali = $this->register();
        $install = '3f2b6c1e-0000-4000-8000-0000000000e1';
        $this->buy($ali, $install, $monthly->id);
        $plans = collect($this->getJson('/v1/premium', $this->h($ali))->json('plans'));
        $this->assertTrue($plans->firstWhere('days', 365)['recommended']);
        $this->assertArrayNotHasKey('recommended', $plans->firstWhere('days', 30));

        PremiumPlan::whereKey($monthly->id)->update(['price_amount' => 1_490_000]); // the next stage of prices
        Carbon::setTestNow(Carbon::now()->addDays(25)); // before the end: the old price, and the purchase page says so
        $kept = collect($this->getJson('/v1/premium', $this->h($ali))->json('plans'))->firstWhere('days', 30);
        $this->assertSame([990_000, 1_490_000], [$kept['price']['amount'], $kept['regularPrice']['amount']]);
        $this->assertArrayNotHasKey('regularPrice', collect($this->getJson('/v1/premium', $this->h($this->register()))->json('plans'))->firstWhere('days', 30));
        $this->buy($ali, $install, $monthly->id);
        $this->assertSame(990_000, (int) DB::table('premium_orders')->where('user_id', $ali->userId)->orderByDesc('created_at')->value('amount'));
        $this->assertSame([3, 1], $this->getJson('/v1/premium', $this->h($ali))->json('status.reminderDays'));
        Carbon::setTestNow(Carbon::now()->addDays(60)); // ran out: today's price
        $this->assertArrayNotHasKey('regularPrice', collect($this->getJson('/v1/premium', $this->h($ali))->json('plans'))->firstWhere('days', 30));
        $this->buy($ali, $install, $monthly->id);
        $this->assertSame(1_490_000, (int) DB::table('premium_orders')->where('user_id', $ali->userId)->orderByDesc('created_at')->value('amount'));
    }

    public function test_gold_recordings_need_a_creator_who_earned_it_and_the_first_one_is_reviewed(): void
    {
        config(['varagh.voices.gold' => ['min_minutes' => 60, 'min_listeners' => 1, 'min_rating' => 0, 'min_votes' => 0, 'min_age_days' => 0,
            'no_copyright_reports' => true, 'first_review' => true]]);
        $sara = $this->register();
        $this->businessOn($sara);
        $this->postJson('/v1/voices', ['title' => 'زود', 'category' => 'story', 'rights' => 'OWN', 'access' => 'GOLD'], $this->h($sara))
            ->assertStatus(403)->assertJsonPath('code', 'GOLD_NOT_ELIGIBLE');
        $free = $this->work($sara, 'اول', 'FREE'); // an hour of audio
        $this->listen($this->register(), $free, 10, '3f2b6c1e-0000-4000-8000-0000000000f1');
        $id = $this->postJson('/v1/voices', ['title' => 'طلایی', 'category' => 'story', 'rights' => 'OWN', 'access' => 'GOLD'], $this->h($sara))->assertCreated()->json('id');
        $this->assertSame('PENDING', DB::table('voice_works')->where('id', $id)->value('gold_status'));
        $this->assertTrue($this->getJson("/v1/voices/{$id}", $this->h($sara))->json('goldPending'));

        // the admin accepts it: gold from now on, and Sara's next gold recording needs no review
        $this->login();
        $this->get(route('panel.voices'))->assertOk()->assertSee('اولین صدای طلایی سازنده‌ها')->assertSee('طلایی');
        $this->post(route('panel.voices.gold', $id), ['accept' => 1])->assertSessionHas('ok');
        $this->assertSame('APPROVED', DB::table('voice_works')->where('id', $id)->value('gold_status'));
        $next = $this->postJson('/v1/voices', ['title' => 'دوم', 'category' => 'story', 'rights' => 'OWN', 'access' => 'GOLD'], $this->h($sara))->assertCreated()->json('id');
        $this->assertNull(DB::table('voice_works')->where('id', $next)->value('gold_status'));
    }

    public function test_the_panel_page_saves_every_number_and_writes_the_stage_into_the_plans(): void
    {
        $this->login();
        $this->get(route('panel.revenue'))->assertOk()->assertSee('مدل درآمد')->assertSee('سهم سازنده‌ها')->assertSee('شروع (بنیان‌گذار)')
            ->assertSee('درآمد مورد انتظار');
        $form = [];
        foreach (RevenueSettings::formValues() as $path => $v) {
            $form[str_replace('.', '__', $path)] = is_bool($v) ? ($v ? '1' : '0') : (string) $v;
        }
        $form['accounting__creator_share_percent'] = '۴۵';
        $form['accounting__min_payout'] = '150,000';
        $form['premium__reminder_days'] = '5، 2';
        $this->post(route('panel.revenue.save'), $form)->assertSessionHas('ok');
        $this->assertSame([45, 1_500_000, [5, 2]], [config('varagh.accounting.creator_share_percent'), config('varagh.accounting.min_payout'), config('varagh.premium.reminder_days')]);
        $this->assertSame(45, RevenueSettings::stored()['accounting.creator_share_percent']);

        $this->post(route('panel.revenue.save'), ['accounting__creator_share_percent' => '140'] + $form)->assertSessionHas('error');

        $this->post(route('panel.revenue.prices'), ['stage' => 'GROWTH', 'prices' => ['GROWTH' => [30 => '149000', 90 => '399000', 365 => '990000']]])->assertSessionHas('ok');
        $this->assertSame(1_490_000, (int) PremiumPlan::where('days', 30)->where('active', true)->value('price_amount'));
        $this->assertSame(9_900_000, (int) PremiumPlan::where('days', 365)->where('active', true)->value('price_amount'));
        $this->get(route('panel.revenue'))->assertSee('کتابخانهٔ متوسط');
    }
}
