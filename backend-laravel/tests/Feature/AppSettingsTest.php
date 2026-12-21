<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** The panel's «ورود و پرداخت»: the admin picks sign-in methods and ways of paying; the app is told only what is on. */
class AppSettingsTest extends TestCase
{
    private function login(): void
    {
        $admin = $this->registerAdmin();
        $this->post('/admin/login', ['email' => $admin->email, 'password' => 'admin password 123']);
    }

    private function save(string $mode, bool $password = false, bool $card = false, bool $crypto = false)
    {
        return $this->post('/admin/app-settings', array_filter([
            'loginMode' => $mode, 'passwordLogin' => $password ? '1' : null, 'payCard' => $card ? '1' : null, 'payCrypto' => $crypto ? '1' : null,
        ]));
    }

    private function methods(): array
    {
        return $this->getJson('/v1/config')->assertOk()->json('loginMethods');
    }

    public function test_the_sign_in_method_is_chosen_in_the_panel(): void
    {
        $this->login();
        $this->get('/admin/app-settings')->assertOk()->assertSee('روش ورود کاربران')->assertSee('هر دو، پشت سر هم')
            ->assertSee('سامانهٔ پیامک (sms.ir) هنوز تنظیم نشده');

        $this->save('GOOGLE')->assertSessionHas('ok');
        $this->assertSame(['password' => false, 'phone' => false, 'oidc' => true], $this->methods());

        $this->save('PHONE')->assertSessionHas('ok');
        $this->assertSame(['password' => false, 'phone' => true, 'oidc' => false], $this->methods());
        $this->assertSame([], $this->getJson('/v1/config')->json('oidcProviders'));

        $this->save('BOTH', password: true)->assertSessionHas('ok');
        $this->assertSame(['password' => true, 'phone' => true, 'oidc' => true], $this->methods());

        // what is off is refused by the server too, not only hidden in the app
        $this->save('GOOGLE');
        $this->postJson('/v1/auth/login', ['email' => 'someone@example.com', 'password' => 'whatever password'])->assertNotFound()->assertJsonPath('code', 'LOGIN_METHOD_DISABLED');
        $this->postJson('/v1/auth/phone/request', ['phone' => '09121234567'])->assertNotFound()->assertJsonPath('code', 'LOGIN_METHOD_DISABLED');

        $this->save('WHATEVER')->assertSessionHasErrors('loginMode');
        $this->assertSame(1, DB::table('audit_log')->where('action', 'APP_SETTINGS_SAVED')->where('details', 'like', 'login=BOTH%')->count());
    }

    public function test_the_ways_of_paying_are_chosen_in_the_panel(): void
    {
        $this->login();
        $reader = $this->register();
        $plan = DB::table('premium_plans')->where('days', 30)->value('id');
        $offer = fn () => $this->getJson('/v1/premium', $this->h($reader))->assertOk()->json();

        // nothing on (as the test .env has it): no buying in the app
        $this->assertSame([false, []], [$offer()['purchaseEnabled'], $offer()['methods']]);

        $this->save('GOOGLE', card: true)->assertSessionHas('ok');
        $this->assertSame([true, ['CARD']], [$offer()['purchaseEnabled'], $offer()['methods']]);
        $this->postJson('/v1/premium/purchase', ['planId' => $plan, 'method' => 'CARD'], $this->h($reader))->assertOk();
        $this->postJson('/v1/premium/purchase', ['planId' => $plan, 'method' => 'CRYPTO'], $this->h($reader))->assertStatus(422);
        $this->get('/admin/app-settings')->assertOk()->assertSee('درگاه آماده است')->assertSee('هنوز درگاه ارز دیجیتال روی سرور تنظیم نشده');

        // crypto on, but this server has no crypto gateway: still not offered
        $this->save('GOOGLE', card: false, crypto: true);
        $this->assertSame([], $offer()['methods']);
        $this->postJson('/v1/premium/purchase', ['planId' => $plan, 'method' => 'CARD'], $this->h($reader))->assertStatus(422);

        $this->save('GOOGLE');
        $this->postJson('/v1/premium/purchase', ['planId' => $plan, 'method' => 'CARD'], $this->h($reader))->assertForbidden()->assertJsonPath('code', 'PURCHASE_DISABLED');
    }

    public function test_only_admins_reach_the_page(): void
    {
        $before = DB::table('app_settings')->orderBy('key')->pluck('value', 'key')->all();
        $this->get('/admin/app-settings')->assertRedirect();
        $this->post('/admin/app-settings', ['loginMode' => 'PHONE'])->assertRedirect();
        $this->assertSame($before, DB::table('app_settings')->orderBy('key')->pluck('value', 'key')->all());
    }
}
