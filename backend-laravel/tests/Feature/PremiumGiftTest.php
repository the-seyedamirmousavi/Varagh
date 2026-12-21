<?php

namespace Tests\Feature;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** The welcome gift: the first installs get months of gold by themselves, the moment the app first talks to the server. */
class PremiumGiftTest extends TestCase
{
    /** @var array<string, \Tests\Session> one signed-in reader per phone: gold belongs to accounts */
    private array $readers = [];

    /** Headers of the reader signed in on [$install] (signed up the first time). */
    private function on(string $install): array
    {
        $this->readers[$install] ??= $this->register();

        return $this->h($this->readers[$install], ['X-Install-Id' => $install]);
    }

    private static function install(int $n): string
    {
        return sprintf('7a1c0000-0000-4000-8000-%012d', $n);
    }

    private function membership(int $n): array
    {
        return $this->getJson('/v1/premium', $this->on(self::install($n)))->assertOk()->json('status');
    }

    public function test_one_campaign_only_once_per_reader_across_installs(): void
    {
        config(['varagh.premium.welcome_gift' => ['enabled' => true, 'days' => 180, 'installs' => 10]]);
        $first = $this->membership(10);
        $this->readers[self::install(11)] = $this->readers[self::install(10)];
        $this->assertTrue($first['active']);
        $this->assertSame($first['endsAt'], $this->membership(11)['endsAt']);
        $this->assertSame(1, \App\Models\PremiumSubscription::whereNotNull('gift_id')->whereNotNull('user_id')->count());
    }

    public function test_the_first_installs_get_six_months_of_gold_and_the_rest_do_not(): void
    {
        // a phone installed before the gift existed is not counted
        $this->membership(0);
        config(['varagh.premium.welcome_gift' => ['enabled' => true, 'name' => 'هدیهٔ نصب', 'installs' => 3, 'days' => 180]]);
        $this->assertFalse($this->membership(0)['active']);

        foreach ([1, 2, 3] as $n) {
            $status = $this->membership($n);
            $this->assertTrue($status['active'], "install $n");
            $this->assertSame('GIFT', $status['source']);
            $this->assertEqualsWithDelta(Carbon::now()->addDays(180)->getTimestampMs(), $status['endsAt'], 5000);
        }
        $this->assertFalse($this->membership(4)['active']); // the fourth: all given
        $this->assertSame(3, (int) DB::table('premium_gifts')->value('granted'));
        $this->assertSame(1, DB::table('premium_gifts')->count());

        // every request of a gifted phone afterwards: still one gift
        $this->membership(1);
        $this->assertSame(3, DB::table('premium_subscriptions')->count());

        // the gift is the real thing: gold books open on that phone
        $admin = $this->registerAdmin();
        $paid = $this->publishedBook($admin, self::unique('Gold'), 'GOLD', self::samplePdf(2000), 0)['id'];
        $this->get("/v1/books/$paid/content", $this->on(self::install(2)))->assertOk();
        $this->get("/v1/books/$paid/content", $this->on(self::install(4)))->assertForbidden()->assertJsonPath('code', 'GOLD_ONLY');
    }

    public function test_the_panel_shows_the_gift_and_starts_or_stops_one(): void
    {
        config(['varagh.premium.welcome_gift' => ['enabled' => true, 'name' => 'هدیهٔ ۱۰۰ نصب اول', 'installs' => 100, 'days' => 180]]);
        $admin = $this->registerAdmin();
        $this->post('/admin/login', ['email' => $admin->email, 'password' => 'admin password 123']);
        $this->membership(1);
        $this->get(route('panel.premium'))->assertOk()->assertSee('هدیهٔ ۱۰۰ نصب اول')->assertSee('در جریان')->assertSee('هدیهٔ نصب');

        $gift = DB::table('premium_gifts')->value('id');
        $this->post(route('panel.premium.gifts.toggle', $gift), ['active' => 0])->assertSessionHas('ok');
        $this->assertFalse($this->membership(2)['active']);

        $this->post(route('panel.premium.gifts'), ['name' => 'یلدا', 'installs' => 10, 'days' => 30])->assertSessionHas('ok');
        $status = $this->membership(3);
        $this->assertTrue($status['active']);
        $this->assertEqualsWithDelta(Carbon::now()->addDays(30)->getTimestampMs(), $status['endsAt'], 5000);
        $this->get(route('panel.premium'))->assertSee('یلدا');
    }

    public function test_switched_off_in_the_configuration_nothing_is_given(): void
    {
        $this->assertFalse($this->membership(1)['active']);
        $this->assertSame(0, DB::table('premium_gifts')->count());
    }
}
