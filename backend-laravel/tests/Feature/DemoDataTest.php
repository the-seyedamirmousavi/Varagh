<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Development servers: sample data in one command, and one-tap sign-in to the sample accounts. */
class DemoDataTest extends TestCase
{
    public function test_demo_sign_in_is_off_unless_switched_on(): void
    {
        $this->assertSame([], $this->getJson('/v1/config')->json('demoAccounts'));
        $this->postJson('/v1/auth/demo', ['account' => 'gold'])->assertForbidden()->assertJsonPath('code', 'DEMO_DISABLED');
    }

    public function test_sample_data_and_one_tap_sign_in(): void
    {
        config(['varagh.auth.demo_login' => true]);
        $this->registerAdmin();
        $this->artisan('varagh:demo-data', ['--fresh' => true])->assertSuccessful();

        $this->assertSame(['reader', 'gold', 'creator', 'creator2'], array_column($this->getJson('/v1/config')->json('demoAccounts'), 'key'));
        $this->assertSame(5, DB::table('voice_works')->where('status', 'PUBLISHED')->count());
        $this->assertGreaterThan(0, DB::table('settlements')->count());
        $sara = DB::table('users')->where('username', 'demo_sara')->value('id');
        $this->assertGreaterThan(0, app(\App\Services\Accounting\AccountingService::class)->balance($sara));
        $this->assertSame(1, DB::table('payout_requests')->where('status', 'PENDING')->count());

        $session = $this->postJson('/v1/auth/demo', ['account' => 'gold'])->assertOk()->json();
        $auth = ['Authorization' => 'Bearer '.$session['accessToken']];
        $this->assertSame('demo_gold', $session['user']['username']);
        $this->assertTrue($this->getJson('/v1/premium', $auth)->json('status.active'));
        $gold = DB::table('voice_works')->where('access', 'GOLD')->value('id');
        $this->assertTrue($this->getJson("/v1/voices/{$gold}", $auth)->json('canListen'));
        $creator = $this->postJson('/v1/auth/demo', ['account' => 'creator'])->json();
        $this->assertTrue($this->getJson('/v1/me/business', ['Authorization' => 'Bearer '.$creator['accessToken']])->json('enabled'));
        $this->postJson('/v1/auth/demo', ['account' => 'nobody'])->assertNotFound();

        // running it again changes nothing that matters
        $this->artisan('varagh:demo-data')->assertSuccessful();
        $this->assertSame(5, DB::table('voice_works')->count());
    }
}
