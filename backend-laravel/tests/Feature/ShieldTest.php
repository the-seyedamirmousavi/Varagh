<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** The shield in front of every request: per-address limits, bans, a spoofed X-Forwarded-For, the panel page. */
class ShieldTest extends TestCase
{
    private const ATTACKER = '203.0.113.7';

    protected function setUp(): void
    {
        parent::setUp();
        config(['varagh.security.shield' => [
            'enabled' => true, 'per_10_seconds' => 5, 'per_minute' => 1000, 'strikes_before_ban' => 3,
            'strike_window_seconds' => 600, 'ban_minutes' => 30, 'allow' => ['198.51.100.0/24'],
        ]]);
    }

    private function as(string $ip, string $url = '/v1/books', array $headers = [])
    {
        $response = $this->withServerVariables(['REMOTE_ADDR' => $ip])->getJson($url, $headers);
        $this->serverVariables = []; // the next request comes from the test machine again

        return $response;
    }

    public function test_a_flood_from_one_address_is_turned_away_and_then_banned(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->as(self::ATTACKER)->assertOk();
        }
        $refused = $this->as(self::ATTACKER)->assertStatus(429)->assertJsonPath('code', 'TOO_MANY_REQUESTS');
        $this->assertNotNull($refused->headers->get('Retry-After'));
        $this->as(self::ATTACKER)->assertStatus(429);
        $this->as(self::ATTACKER)->assertStatus(429); // the third strike bans
        $this->assertSame('AUTO', DB::table('shield_bans')->where('ip', self::ATTACKER)->value('reason'));
        $this->assertGreaterThan(600, (int) $this->as(self::ATTACKER)->headers->get('Retry-After'));

        // everyone else goes on, and the health check is never counted
        $this->as('203.0.113.8')->assertOk();
        $this->withServerVariables(['REMOTE_ADDR' => self::ATTACKER])->get('/up')->assertOk();
        $this->serverVariables = [];
        // the site gets a short Persian page instead of JSON
        $this->withServerVariables(['REMOTE_ADDR' => self::ATTACKER])->get('/')->assertStatus(429)->assertSee('کمی بعد دوباره امتحان کنید');
        $this->serverVariables = [];
    }

    public function test_a_made_up_forwarded_address_does_not_open_a_new_allowance(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->as(self::ATTACKER, '/v1/books', ['X-Forwarded-For' => "10.9.9.$i"])->assertOk();
        }
        // the client is not a proxy we know: its X-Forwarded-For is ignored and it is still the same address
        $this->as(self::ATTACKER, '/v1/books', ['X-Forwarded-For' => '10.9.9.99'])->assertStatus(429);

        // through the host's own proxy (a private address) the real client address is used
        for ($i = 0; $i < 6; $i++) {
            $this->as('10.0.0.2', '/v1/books', ['X-Forwarded-For' => '203.0.113.'.(50 + $i)])->assertOk();
        }
    }

    public function test_allowed_addresses_and_the_switch(): void
    {
        for ($i = 0; $i < 12; $i++) {
            $this->as('198.51.100.20')->assertOk();
        }
        config(['varagh.security.shield.enabled' => false]);
        for ($i = 0; $i < 12; $i++) {
            $this->as(self::ATTACKER)->assertOk();
        }
    }

    public function test_the_panel_lists_bans_and_bans_and_unbans_by_hand(): void
    {
        $admin = $this->registerAdmin();
        config(['varagh.security.shield.per_10_seconds' => 1000]);
        $this->post('/admin/login', ['email' => $admin->email, 'password' => 'admin password 123']);
        $this->get('/admin/security')->assertOk()->assertSee('هیچ نشانی‌ای بسته نیست')->assertSee('VARAGH_TRUSTED_PROXIES');

        $this->post('/admin/security/ban', ['ip' => self::ATTACKER, 'minutes' => 60])->assertSessionHas('ok');
        $this->get('/admin/security')->assertOk()->assertSee(self::ATTACKER)->assertSee('به دست مدیر');
        $this->as(self::ATTACKER)->assertStatus(429);
        $this->post('/admin/security/unban', ['ip' => self::ATTACKER])->assertSessionHas('ok');
        $this->as(self::ATTACKER)->assertOk();

        $this->post('/admin/security/ban', ['ip' => 'not-an-ip', 'minutes' => 60])->assertSessionHasErrors('ip');
        $this->post('/admin/security/ban', ['ip' => '127.0.0.1', 'minutes' => 60])->assertSessionHas('error');
    }
}
