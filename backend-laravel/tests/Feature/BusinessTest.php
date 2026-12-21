<?php

namespace Tests\Feature;

use App\Services\Accounting\AccountingService;
use App\Services\Commerce\PremiumService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Session;
use Tests\TestCase;

/**
 * Business mode and the creators' web dashboard: switching it on in settings, a fuller public profile with a
 * checklist, the payout account, the one-time dashboard link, the numbers and charts, and withdrawals end to end.
 */
class BusinessTest extends TestCase
{
    private const IBAN = 'IR270170000000100324200001';

    public function test_personal_bio_can_change_after_leaving_business(): void
    {
        $me = $this->register();
        $this->getJson('/v1/me/business', $this->h($me))->assertOk();
        DB::table('business_profiles')->where('user_id', $me->userId)->update(['enabled' => false, 'about' => 'قبلی']);
        foreach (['خواننده', '', 'دوستدار داستان'] as $bio) {
            $this->patchJson('/v1/me', ['bio' => $bio], $this->h($me))->assertOk()->assertJsonPath('bio', $bio);
            $this->getJson('/v1/me', $this->h($me))->assertOk()->assertJsonPath('bio', $bio);
        }
        $this->assertDatabaseHas('business_profiles', ['user_id' => $me->userId, 'enabled' => false, 'about' => 'قبلی']);
    }

    public function test_business_mode_gives_a_fuller_public_profile(): void
    {
        $me = $this->register();
        $b = $this->getJson('/v1/me/business', $this->h($me))->assertOk()->json();
        $this->assertSame([true, 0], [$b['enabled'], array_sum(array_map('intval', $b['checklist']))]);

        $this->putJson('/v1/me/business/enabled', ['enabled' => true], $this->h($me))->assertOk()->assertJsonPath('enabled', true);
        $this->assertTrue((bool) DB::table('users')->where('id', $me->userId)->value('is_public'));
        $this->patchJson('/v1/me/business', ['kind' => 'nope'], $this->h($me))->assertUnprocessable()->assertJsonPath('code', 'INVALID_KIND');
        $this->patchJson('/v1/me/business', ['website' => 'varagh.ir'], $this->h($me))->assertUnprocessable()->assertJsonPath('code', 'INVALID_WEBSITE');
        $this->patchJson('/v1/me/business', ['categories' => ['story', 'nope']], $this->h($me))->assertUnprocessable();
        $b = $this->patchJson('/v1/me/business', [
            'kind' => 'podcaster', 'brandName' => 'صدای سارا', 'headline' => 'پادکست کتاب‌های کلاسیک', 'categories' => ['story', 'poetry'],
            'about' => str_repeat('کتاب‌های خوب را با صدای گرم می‌خوانم. ', 3), 'instagram' => '@sara.voice', 'city' => 'شیراز',
        ], $this->h($me))->assertOk()->json();
        $this->assertSame(['PODCASTER', 'sara.voice', ['story', 'poetry']], [$b['kind'], $b['instagram'], $b['categories']]);
        $this->assertSame(50, $b['completeness']); // 2 of 4: categories and contact; no avatar or payout account

        $this->putJson('/v1/me/business/payout', ['iban' => 'IR000000000000000000000000', 'payoutName' => 'سارا'], $this->h($me))->assertUnprocessable()->assertJsonPath('code', 'INVALID_IBAN');
        $b = $this->putJson('/v1/me/business/payout', ['iban' => 'ir27 0170 0000 0010 0324 2000 01', 'payoutName' => 'سارا رستمی'], $this->h($me))->assertOk()->json();
        $this->assertSame('0001', $b['ibanLast4']);
        $this->assertArrayNotHasKey('iban', $b);
        $this->assertStringNotContainsString(self::IBAN, (string) DB::table('business_profiles')->value('iban_encrypted')); // kept encrypted

        // listeners see the brand and the business card on the creator's page
        $username = DB::table('users')->where('id', $me->userId)->value('username');
        $page = $this->getJson("/v1/creators/{$username}")->assertOk()->json();
        $this->assertSame(['صدای سارا', 'PODCASTER', 'پادکستر', 'شیراز'], [$page['displayName'], $page['business']['kind'], $page['business']['kindName'], $page['business']['city']]);
        $this->assertArrayNotHasKey('iban', $page['business']);

        // The legacy endpoint cannot turn off creator access.
        $this->putJson('/v1/me/business/enabled', ['enabled' => false], $this->h($me))->assertOk()->assertJsonPath('enabled', true);
        $this->postJson('/v1/voices', ['title' => 'x'], $this->h($me))->assertCreated();
        $this->assertArrayHasKey('business', $this->getJson("/v1/creators/{$username}")->json());
    }

    public function test_the_app_opens_the_web_dashboard_with_a_one_time_link(): void
    {
        $me = $this->businessOn($this->register());
        $this->get('/dashboard')->assertRedirect(route('dashboard.login'));
        $this->get('/dashboard/login')->assertOk()->assertSee('داشبورد سازندهٔ ورق');
        $url = $this->postJson('/v1/me/dashboard-link', [], $this->h($me))->assertOk()->json('url');
        $path = parse_url($url, PHP_URL_PATH);
        $this->get($path)->assertRedirect(route('dashboard.home'));
        $this->get('/dashboard')->assertOk()->assertSee('نمای کلی')->assertSee('<svg', false);
        foreach (['works', 'payouts', 'profile'] as $page) {
            $this->get("/dashboard/{$page}")->assertOk();
        }
        $this->post('/dashboard/logout')->assertRedirect(route('dashboard.login'));
        $this->get($path)->assertRedirect(route('dashboard.login')); // used up
        $this->get('/dashboard')->assertRedirect(route('dashboard.login'));

        $late = parse_url($this->postJson('/v1/me/dashboard-link', [], $this->h($me))->json('url'), PHP_URL_PATH);
        Carbon::setTestNow(Carbon::now()->addMinutes(11));
        $this->get($late)->assertRedirect(route('dashboard.login')); // expired
    }

    private function signIn(Session $me): void
    {
        $this->get(parse_url($this->postJson('/v1/me/dashboard-link', [], $this->h($me))->json('url'), PHP_URL_PATH));
    }

    public function test_earnings_views_and_withdrawals_end_to_end(): void
    {
        config(['varagh.premium.purchase_enabled' => true, 'varagh.payment.sandbox.enabled' => true, 'varagh.payment.default_provider' => 'SANDBOX']);
        Carbon::setTestNow(Carbon::parse('2026-11-01 00:00', 'Asia/Tehran'));
        $plan = app(PremiumService::class)->createPlan($this->registerAdmin()->userId, 'یک‌ماهه', 30, 30_000_000);
        $sara = $this->businessOn($this->register());
        $fan = $this->register();
        $phone = '3f2b6c1e-0000-4000-8000-0000000000c1';
        $started = $this->postJson('/v1/premium/purchase', ['planId' => $plan->id, 'method' => 'CARD'], $this->h($fan, ['X-Install-Id' => $phone]))->json();
        $location = $this->post('/v1/payments/sandbox/pay/'.basename(parse_url($started['paymentUrl'], PHP_URL_PATH)).'/complete', ['result' => 'pay'])->headers->get('Location');
        $this->get(parse_url($location, PHP_URL_PATH).'?'.parse_url($location, PHP_URL_QUERY));

        $work = $this->postJson('/v1/voices', ['title' => 'شازده کوچولو', 'category' => 'story', 'rights' => 'OWN', 'access' => 'GOLD'], $this->h($sara))->json('id');
        $this->post("/v1/voices/{$work}/chapters", ['title' => 'یک', 'durationMs' => 3_600_000, 'file' => self::file('a.mp3', self::sampleMp3(4000))], $this->h($sara, ['Accept' => 'application/json']));
        $this->postJson("/v1/voices/{$work}/publish", ['rightsConfirmed' => true], $this->h($sara))->assertOk();
        Carbon::setTestNow(Carbon::parse('2026-11-12 10:00', 'Asia/Tehran'));
        for ($i = 0; $i < 3; $i++) {
            $this->postJson("/v1/voices/{$work}/listen", ['positionMs' => 600_000 * ($i + 1), 'listenedMs' => 600_000], $this->h($fan, ['X-Install-Id' => $phone]))->assertNoContent();
        }
        $this->postJson("/v1/voices/{$work}/listen", ['positionMs' => 60_000, 'listenedMs' => 60_000], $this->h($sara))->assertNoContent(); // her own: never counted

        // the running month: an estimate (half of what the fan's 11.5 days so far are worth)
        $this->signIn($sara);
        $this->get('/dashboard')->assertOk()->assertSee('درآمد این ماه (تخمینی)');
        $o = app(\App\Services\Business\CreatorDashboardService::class)->overview($sara->userId);
        $this->assertSame([30, 30, 1], [$o['thisMonth']['minutes'], $o['thisMonth']['goldMinutes'], $o['thisMonth']['listeners']]);
        $this->assertTrue($o['months'][11]['estimate']);
        $this->assertEqualsWithDelta(15_000_000 * 11.4167 / 30, $o['estimate'], 20_000);
        $this->assertSame(30, $o['days'][29]['goldMinutes']);
        $works = app(\App\Services\Business\CreatorDashboardService::class)->works($sara->userId);
        $this->assertSame([30, 30, 1], [$works[0]['goldMinutesMonth'], $works[0]['minutesMonth'], $works[0]['listenersMonth']]);

        // the month closes by itself; the dashboard shows what is earned
        Carbon::setTestNow(Carbon::parse('2026-12-05 10:00', 'Asia/Tehran'));
        app(AccountingService::class)->closePastMonths();
        $o = app(\App\Services\Business\CreatorDashboardService::class)->overview($sara->userId);
        $this->assertSame([15_000_000, 15_000_000, false], [$o['balance'], $o['months'][10]['earned'], $o['months'][10]['estimate']]);
        $this->assertSame(15_000_000, app(\App\Services\Business\CreatorDashboardService::class)->works($sara->userId)[0]['earned']);

        // withdrawing: the account first, then a request, which the admin pays
        $this->signIn($sara);
        $this->post('/dashboard/payouts', ['amount' => '500000'])->assertSessionHas('error'); // no account yet
        $this->post('/dashboard/profile', ['brandName' => 'صدای سارا', 'kind' => 'NARRATOR', 'iban' => self::IBAN, 'payoutName' => 'سارا رستمی'])->assertSessionHas('ok');
        $this->post('/dashboard/payouts', ['amount' => '50,000'])->assertSessionHas('error');        // below the minimum (100,000 toman)
        $this->post('/dashboard/payouts', ['amount' => '2000000'])->assertSessionHas('error');       // more than 1,500,000 toman
        $this->post('/dashboard/payouts', ['amount' => '۱٬۰۰۰٬۰۰۰'])->assertSessionHas('ok');
        $this->post('/dashboard/payouts', ['amount' => '200000'])->assertSessionHas('error');        // one at a time
        $this->get('/dashboard/payouts')->assertOk()->assertSee('در انتظار واریز')->assertSee('۵۰۰٬۰۰۰'); // what is left to ask for

        $admin = $this->registerAdmin();
        $this->post('/admin/login', ['email' => $admin->email, 'password' => 'admin password 123']);
        $this->get(route('panel.accounting'))->assertOk()->assertSee(self::IBAN)->assertSee('سارا رستمی');
        $id = DB::table('payout_requests')->value('id');
        $this->post(route('panel.accounting.requests.paid', $id), ['note' => 'پیگیری ۷۷۱'])->assertSessionHas('ok');
        $this->post(route('panel.accounting.requests.paid', $id))->assertSessionHas('error'); // once
        $this->assertSame(5_000_000, app(AccountingService::class)->balance($sara->userId));
        $this->assertSame('PAID', DB::table('payout_requests')->value('status'));
        $this->assertSame(1, DB::table('journal_entries')->where('kind', 'PAYOUT')->where('ref_type', 'PayoutRequest')->count());

        // and a rejected one leaves the balance alone
        $this->signIn($sara);
        $this->post('/dashboard/payouts', ['amount' => '300000'])->assertSessionHas('ok');
        $this->post('/admin/login', ['email' => $admin->email, 'password' => 'admin password 123']);
        $this->post(route('panel.accounting.requests.reject', DB::table('payout_requests')->where('status', 'PENDING')->value('id')), ['reason' => 'شبا با نام نمی‌خواند'])->assertSessionHas('ok');
        $this->assertSame(5_000_000, app(AccountingService::class)->balance($sara->userId));
        $this->signIn($sara);
        $this->get('/dashboard/payouts')->assertSee('پرداخت شد')->assertSee('رد شد')->assertSee('شبا با نام نمی‌خواند');
    }

    public function test_the_dashboard_offers_google_sign_in_with_a_nonce(): void
    {
        config(['varagh.auth.oidc_providers' => [['id' => 'google', 'name' => 'Google', 'issuer' => 'https://accounts.google.com', 'client_ids' => ['web-client'], 'app_client_id' => 'web-client']]]);
        $page = $this->get('/dashboard/login')->assertOk()->assertSee('data-client_id="web-client"', false)->assertSee('accounts.google.com/gsi/client');
        $this->assertNotNull(session('dashboard_google_nonce'));
        $this->post('/dashboard/google', ['credential' => 'not-a-token'])->assertRedirect(route('dashboard.login'))->assertSessionHas('error');
        $this->get('/dashboard')->assertRedirect(route('dashboard.login'));
    }
}
