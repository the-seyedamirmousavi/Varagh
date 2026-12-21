<?php

namespace Tests\Feature;

use App\Services\Commerce\PremiumService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** The gold membership: the panel grants it, readers buy it (bank card or crypto), and every book is free while it runs. */
class PremiumTest extends TestCase
{
    /** @var array<string, \Tests\Session> one signed-in reader per phone: gold belongs to accounts */
    private array $readers = [];

    /** Headers of the reader signed in on [$install] (signed up the first time). */
    private function on(string $install): array
    {
        $this->readers[$install] ??= $this->register();

        return $this->h($this->readers[$install], ['X-Install-Id' => $install]);
    }

    private const PHONE = '3f2b6c1e-0000-4000-8000-000000000001';

    private const OTHER = '3f2b6c1e-0000-4000-8000-000000000002';

    private function premium(string $install): array
    {
        return $this->getJson('/v1/premium', $this->on($install))->assertOk()->json();
    }

    private function grant(string $install, ?int $days): void
    {
        app(PremiumService::class)->grant($this->registerAdmin()->userId, $install, null, $days, null);
    }

    private function buy(string $install, string $planId, string $method): TestResponse
    {
        return $this->postJson('/v1/premium/purchase', ['planId' => $planId, 'method' => $method], $this->on($install));
    }

    /** Pays (or cancels) at the simulated gateway and lets the browser come back; returns the result page. */
    private function finishAtGateway(string $paymentUrl, bool $pay = true): TestResponse
    {
        $reference = basename(parse_url($paymentUrl, PHP_URL_PATH));
        $location = $this->post("/v1/payments/sandbox/pay/{$reference}/complete", ['result' => $pay ? 'pay' : 'cancel'])
            ->assertStatus(303)->headers->get('Location');

        return $this->get(parse_url($location, PHP_URL_PATH).'?'.parse_url($location, PHP_URL_QUERY));
    }

    public function test_a_member_opens_every_gold_book(): void
    {
        $admin = $this->registerAdmin();
        $paid = $this->publishedBook($admin, self::unique('Gold'), 'GOLD', self::samplePdf(2500), 0)['id'];
        $this->assertFalse($this->premium(self::PHONE)['status']['active']);
        $this->get("/v1/books/$paid/content", $this->on(self::PHONE))->assertForbidden()->assertJsonPath('code', 'GOLD_ONLY');

        $this->grant(self::PHONE, 30);
        // not signed in: never gold, even on this phone, and a gold book asks to sign in
        $this->assertFalse($this->getJson('/v1/premium', ['X-Install-Id' => self::PHONE])->json('status.active'));
        $this->get("/v1/books/$paid/content", ['X-Install-Id' => self::PHONE])->assertUnauthorized();
        $status = $this->premium(self::PHONE)['status'];
        $this->assertTrue($status['active']);
        $this->assertSame('ADMIN', $status['source']);
        $this->assertEqualsWithDelta(Carbon::now()->addDays(30)->getTimestampMs(), $status['endsAt'], 5000);

        // the store marks it gold, and it opens for the member
        $detail = $this->getJson("/v1/books/$paid", $this->on(self::PHONE))->json();
        $this->assertSame('GOLD', $detail['access']);
        $this->assertArrayNotHasKey('discount', $detail);
        $this->get("/v1/books/$paid/content", $this->on(self::PHONE))->assertOk();
        $this->assertTrue($this->getJson("/v1/books/$paid/access", $this->on(self::PHONE))->json('owned'));
        // another phone does not
        $this->get("/v1/books/$paid/content", $this->on(self::OTHER))->assertForbidden();
        // another account signing in on the same phone does not get the gold of the first
        $second = $this->register();
        $this->assertFalse($this->getJson('/v1/premium', $this->h($second, ['X-Install-Id' => self::PHONE]))->json('status.active'));
    }

    public function test_stretches_add_up_and_end_on_time(): void
    {
        $this->grant(self::PHONE, 7);
        $first = $this->premium(self::PHONE)['status']['endsAt'];
        $this->grant(self::PHONE, 10); // starts when the first week ends
        $status = $this->premium(self::PHONE)['status'];
        $this->assertSame($first + 10 * 86_400_000, $status['endsAt']);

        Carbon::setTestNow(Carbon::now()->addDays(12));
        try {
            $this->assertTrue($this->premium(self::PHONE)['status']['active']);
            Carbon::setTestNow(Carbon::now()->addDays(6));
            $this->assertFalse($this->premium(self::PHONE)['status']['active']);
        } finally {
            Carbon::setTestNow();
        }
        // the activation codes of the first draft are gone
        $this->postJson('/v1/premium/redeem', ['code' => 'VRG-AAAA-BBBB'], $this->on(self::PHONE))->assertNotFound();
    }

    public function test_the_panel_grants_and_revokes(): void
    {
        $admin = $this->registerAdmin();
        $this->post('/admin/login', ['email' => $admin->email, 'password' => 'admin password 123']);
        $this->get(route('panel.premium'))->assertOk()->assertSee('الان کسی اشتراک جاری ندارد')->assertDontSee('کد فعال‌سازی');

        $this->post(route('panel.premium.grant'), ['installId' => strtoupper(self::PHONE), 'days' => '', 'note' => 'همکار'])->assertSessionHas('ok');
        $status = $this->premium(self::PHONE)['status'];
        $this->assertTrue($status['active']);
        $this->assertTrue($status['lifetime']);
        $this->assertArrayNotHasKey('endsAt', $status);
        $this->get(route('panel.premium'))->assertSee('همیشگی')->assertSee('همکار');
        $this->get(route('panel.analytics.install', self::PHONE))->assertOk()->assertSee('این گوشی عضو طلایی است');

        $id = DB::table('premium_subscriptions')->value('id');
        $this->post(route('panel.premium.revoke', $id))->assertSessionHas('ok');
        $this->assertFalse($this->premium(self::PHONE)['status']['active']);
        $this->post(route('panel.premium.grant'), ['installId' => 'not-an-id'])->assertSessionHas('error');

        $this->post(route('panel.premium.plans'), ['name' => 'یک‌ماهه', 'days' => 30, 'price' => 2500000, 'priceUsd' => '2.99'])->assertSessionHas('ok');
        $this->assertSame(299, (int) DB::table('premium_plans')->where('price_amount', 2500000)->value('price_usd_cents'));
        $this->get(route('panel.premium'))->assertSee('$2.99');
    }

    public function test_the_panel_makes_a_friend_gold_by_phone_number(): void
    {
        $admin = $this->registerAdmin();
        $this->post('/admin/login', ['email' => $admin->email, 'password' => 'admin password 123']);
        $friend = $this->register();
        DB::table('users')->where('id', $friend->userId)->update(['phone' => '+989121234567', 'display_name' => 'سارا']);

        // nobody with this number yet: said in words, nothing granted
        $this->post(route('panel.premium.grant'), ['who' => '09120000000', 'days' => 30])->assertSessionHas('error');
        $this->assertSame(0, DB::table('premium_subscriptions')->count());

        // the number as people type it: Persian digits, with 0
        $this->post(route('panel.premium.grant'), ['who' => '۰۹۱۲ ۱۲۳ ۴۵۶۷', 'days' => 30, 'note' => 'دوست'])->assertSessionHas('ok');
        $mine = $this->getJson('/v1/premium', $this->h($friend, ['X-Install-Id' => self::OTHER]))->json('status');
        $this->assertTrue($mine['active']);
        $this->assertEqualsWithDelta(Carbon::now()->addDays(30)->getTimestampMs(), $mine['endsAt'], 5000);

        // the members list says who it is, and the user page shows it and can extend it
        $this->get(route('panel.premium'))->assertSee('سارا')->assertSee('****4567')->assertSee('دوست');
        $this->get(route('panel.premium', ['q' => '09121234567']))->assertSee('سارا');
        $this->get(route('panel.users.show', $friend->userId))->assertSee('👑 تا')->assertSee('تمدید طلایی');
        $this->get(route('panel.users'))->assertSee('👑');
        $this->post(route('panel.premium.grant'), ['userId' => $friend->userId, 'days' => 30])->assertSessionHas('ok');
        $later = $this->getJson('/v1/premium', $this->h($friend, ['X-Install-Id' => self::OTHER]))->json('status');
        $this->assertEqualsWithDelta(Carbon::now()->addDays(60)->getTimestampMs(), $later['endsAt'], 5000); // added after the first month
        // by e-mail too
        $this->post(route('panel.premium.grant'), ['who' => strtoupper($friend->email), 'days' => 1])->assertSessionHas('ok');
    }

    public function test_the_three_gold_plans(): void
    {
        $plans = $this->getJson('/v1/premium', ['X-Install-Id' => self::PHONE])->assertOk()->json('plans');
        // one month 300,000 toman, three months 600,000, one year 1,000,000 (in rials)
        $this->assertSame([[30, 3_000_000], [90, 6_000_000], [365, 10_000_000]], array_map(fn ($p) => [$p['days'], $p['price']['amount']], $plans));
        $this->assertSame(['یک‌ماهه', 'سه‌ماهه', 'یک‌ساله'], array_column($plans, 'name'));
    }

    public function test_buying_a_plan_by_bank_card(): void
    {
        $admin = $this->registerAdmin();
        $plan = app(PremiumService::class)->createPlan($admin->userId, 'یک‌ماهه', 30, 250000);
        $offer = $this->premium(self::PHONE);
        $this->assertFalse($offer['purchaseEnabled']);
        $this->assertSame([], $offer['methods']);
        $this->assertSame('یک‌ماهه', $offer['plans'][0]['name']);
        $this->assertSame(250000, $offer['plans'][0]['price']['amount']);
        $this->assertArrayNotHasKey('priceUsd', $offer['plans'][0]);
        $this->buy(self::PHONE, $plan->id, 'CARD')->assertForbidden();

        config(['varagh.premium.purchase_enabled' => true, 'varagh.payment.sandbox.enabled' => true, 'varagh.payment.default_provider' => 'SANDBOX']);
        $this->assertSame(['CARD'], $this->premium(self::PHONE)['methods']);
        $started = $this->buy(self::PHONE, $plan->id, 'CARD')->assertOk()->json();
        $this->assertSame('SANDBOX', $started['provider']);
        $this->assertFalse($this->premium(self::PHONE)['status']['active']); // not before the gateway says so

        $this->finishAtGateway($started['paymentUrl'])->assertOk()->assertSee('اشتراک طلایی شما فعال شد')->assertSee('premium=1&amp;status=paid', false);
        $status = $this->premium(self::PHONE)['status'];
        $this->assertTrue($status['active']);
        $this->assertSame('PURCHASE', $status['source']);
        $order = DB::table('premium_orders')->first();
        $this->assertSame(['PAID', 250000, 'IRR'], [$order->status, (int) $order->amount, $order->currency]);
        // the browser comes back twice: one membership
        $reference = basename(parse_url($started['paymentUrl'], PHP_URL_PATH));
        $this->get("/v1/premium/callback/sandbox?ref={$reference}&status=ok")->assertOk();
        $this->assertSame(1, DB::table('premium_subscriptions')->count());

        // cancelled at the gateway: nothing; a plan without a dollar price cannot be paid in crypto
        $again = $this->buy(self::OTHER, $plan->id, 'CARD')->json();
        $this->finishAtGateway($again['paymentUrl'], pay: false)->assertOk()->assertSee('پرداخت لغو شد');
        $this->assertFalse($this->premium(self::OTHER)['status']['active']);
        $this->buy(self::OTHER, $plan->id, 'CRYPTO')->assertUnprocessable()->assertJsonPath('code', 'PAYMENT_PROVIDER_UNAVAILABLE');
    }

    public function test_buying_a_plan_through_zarinpal(): void
    {
        $admin = $this->registerAdmin();
        $plan = app(PremiumService::class)->createPlan($admin->userId, 'یک‌ماهه', 30, 250000);
        config(['varagh.premium.purchase_enabled' => true, 'varagh.payment.sandbox.enabled' => false, 'varagh.payment.default_provider' => 'ZARINPAL',
            'varagh.payment.zarinpal.enabled' => true, 'varagh.payment.zarinpal.merchant_id' => '']);
        // No merchant id yet: no bank gateway, the app offers no card payment.
        $this->assertSame([], $this->premium(self::PHONE)['methods']);

        config(['varagh.payment.zarinpal.merchant_id' => '00000000-0000-0000-0000-000000000000']);
        $this->assertSame(['CARD'], $this->premium(self::PHONE)['methods']);
        \Illuminate\Support\Facades\Http::fake([
            'payment.zarinpal.com/pg/v4/payment/request.json' => \Illuminate\Support\Facades\Http::response(['data' => ['code' => 100, 'authority' => 'A00000000000000000000000000000000042'], 'errors' => []]),
            'payment.zarinpal.com/pg/v4/payment/verify.json' => \Illuminate\Support\Facades\Http::response(['data' => ['code' => 100, 'ref_id' => 98765], 'errors' => []]),
        ]);
        $started = $this->buy(self::PHONE, $plan->id, 'CARD')->assertOk()->json();
        $this->assertSame('ZARINPAL', $started['provider']);
        $this->assertSame('https://payment.zarinpal.com/pg/StartPay/A00000000000000000000000000000000042', $started['paymentUrl']);
        \Illuminate\Support\Facades\Http::assertSent(fn ($r) => str_contains($r->url(), 'request.json') && $r['amount'] === 250000
            && str_contains($r['callback_url'], '/v1/premium/callback/zarinpal'));

        // Zarinpal sends the browser back; the server asks Zarinpal for the exact amount before granting gold.
        $this->get('/v1/premium/callback/zarinpal?Authority=A00000000000000000000000000000000042&Status=OK')->assertOk()->assertSee('اشتراک طلایی شما فعال شد');
        \Illuminate\Support\Facades\Http::assertSent(fn ($r) => str_contains($r->url(), 'verify.json') && $r['amount'] === 250000
            && $r['authority'] === 'A00000000000000000000000000000000042');
        $this->assertTrue($this->premium(self::PHONE)['status']['active']);
    }

    public function test_sep_requires_a_verified_matching_receipt_and_settles_once(): void
    {
        $admin = $this->registerAdmin();
        $plan = app(PremiumService::class)->createPlan($admin->userId, 'یک‌ماهه', 30, 250000);
        $settings = \App\Services\Settings\AppSettings::class;
        $gateway = \App\Services\Commerce\Payment\SepGateway::class;
        $http = \Illuminate\Support\Facades\Http::class;
        $settings::saveSep($admin->userId, false, 1234, 20);
        $this->assertSame([], $this->premium(self::PHONE)['methods']);
        $settings::saveSep($admin->userId, true, 1234, 20);
        $this->assertSame(['CARD'], $this->premium(self::PHONE)['methods']);

        $callback = '';
        $reservation = '';
        $amount = 249999;
        $http::preventStrayRequests();
        $http::fake([
            $gateway::CHECKOUT => function ($request) use (&$callback, &$reservation, $http) {
                $callback = parse_url($request['RedirectUrl'], PHP_URL_PATH);
                $reservation = $request['ResNum'];
                $this->assertSame('1234', $request['TerminalId']);
                $this->assertSame(250000, $request['Amount']);
                return $http::response(['status' => 1, 'token' => str_repeat('a', 32)]);
            },
            'sep.shaparak.ir/verifyTxnRandomSessionkey/ipg/VerifyTransaction' => function ($request) use (&$amount, $http) {
                $this->assertSame(1234, $request['TerminalNumber']);
                return $http::response(['Success' => true, 'ResultCode' => 0, 'TransactionDetail' => [
                    'RefNum' => $request['RefNum'], 'TerminalNumber' => 1234,
                    'OrginalAmount' => $amount, 'AffectiveAmount' => $amount,
                ]]);
            },
        ]);
        $started = $this->buy(self::PHONE, $plan->id, 'CARD')->assertOk()->assertJsonPath('provider', 'SEP')->json();
        $this->get(parse_url($started['paymentUrl'], PHP_URL_PATH))->assertOk()->assertSee('ادامه به درگاه سامان');
        $params = ['MID' => '17527253', 'ResNum' => $reservation, 'State' => 'OK', 'Status' => '2', 'RefNum' => 'receipt/1'];
        $this->post($callback, ['ResNum' => 'wrong'] + $params)->assertOk();
        $this->post($callback, $params)->assertOk();
        $this->assertSame('PENDING', DB::table('premium_orders')->where('id', $started['orderId'])->value('status'));
        $this->assertSame(0, DB::table('premium_subscriptions')->count());

        $amount = 250000;
        $settings::saveSep($admin->userId, false, 5678, 20);
        $this->post($callback, $params)->assertOk()->assertSee('اشتراک طلایی شما فعال شد');
        $this->post($callback, $params)->assertOk()->assertSee('اشتراک طلایی شما فعال شد');
        $this->assertSame(1, DB::table('premium_subscriptions')->count());
        $this->assertSame(1, DB::table('sep_payment_receipts')->count());
        $http::assertSentCount(3);
    }

    public function test_buying_a_plan_in_crypto(): void
    {
        $admin = $this->registerAdmin();
        $cardOnly = app(PremiumService::class)->createPlan($admin->userId, 'یک‌ماهه', 30, 250000);
        $plan = app(PremiumService::class)->createPlan($admin->userId, 'یک‌ساله', 365, 2000000, 1999);
        config(['varagh.premium.purchase_enabled' => true, 'varagh.payment.crypto_sandbox.enabled' => true, 'varagh.payment.sandbox.enabled' => false]);

        $offer = $this->premium(self::PHONE);
        $this->assertSame(['CRYPTO'], $offer['methods']);
        $yearly = collect($offer['plans'])->firstWhere('id', $plan->id);
        $this->assertSame(['amount' => 1999, 'currency' => 'USD'], $yearly['priceUsd']);
        $this->buy(self::PHONE, $cardOnly->id, 'CRYPTO')->assertUnprocessable()->assertJsonPath('code', 'NO_CRYPTO_PRICE');
        $this->buy(self::PHONE, $plan->id, 'CARD')->assertUnprocessable()->assertJsonPath('code', 'PAYMENT_PROVIDER_UNAVAILABLE');

        $started = $this->buy(self::PHONE, $plan->id, 'crypto')->assertOk()->json();
        $this->assertSame(['CRYPTO_SANDBOX', 'CRYPTO'], [$started['provider'], $started['method']]);
        $this->assertStringContainsString('/premium/callback/crypto_sandbox', $this->finishAtGateway($started['paymentUrl'])->assertOk()->assertSee('اشتراک طلایی شما فعال شد')->baseRequest->getRequestUri());
        $order = DB::table('premium_orders')->first();
        $this->assertSame(['PAID', 1999, 'USD', 'CRYPTO_SANDBOX'], [$order->status, (int) $order->amount, $order->currency, $order->provider]);
        $status = $this->premium(self::PHONE)['status'];
        $this->assertTrue($status['active']);
        $this->assertEqualsWithDelta(Carbon::now()->addDays(365)->getTimestampMs(), $status['endsAt'], 5000);
    }

    public function test_the_crypto_sandbox_is_refused_in_production(): void
    {
        $config = config('varagh');
        $config['payment']['crypto_sandbox']['enabled'] = true;
        $this->expectException(\App\Support\SetupException::class);
        \App\Support\StartupGuard::check($config, true);
    }

    public function test_dollars_and_crypto_stay_hidden_until_switched_on(): void
    {
        config(['varagh.premium.crypto_visible' => false, 'varagh.premium.purchase_enabled' => true, 'varagh.payment.crypto_sandbox.enabled' => true, 'varagh.payment.sandbox.enabled' => true]);
        $plan = app(PremiumService::class)->createPlan($this->registerAdmin()->userId, 'یک‌ساله', 365, 2000000, 1999);
        $offer = $this->premium(self::PHONE);
        $this->assertSame(['CARD'], $offer['methods']);
        $this->assertArrayNotHasKey('priceUsd', $offer['plans'][0]);
        $this->buy(self::PHONE, $plan->id, 'CRYPTO')->assertUnprocessable()->assertJsonPath('code', 'PAYMENT_PROVIDER_UNAVAILABLE');
    }
}

