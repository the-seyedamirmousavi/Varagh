<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\Support\TestIdentity;
use Tests\TestCase;

/** Phone + SMS sign-in, OpenID Connect sign-in, the public config and anonymous access to free books. */
class LoginTest extends TestCase
{
    private static int $phones = 0;

    /** @return array{0: string, 1: string} [national form, E.164] */
    private function newPhone(): array
    {
        $digits = str_pad((string) ((++self::$phones * 7919 + hrtime(true) % 1000000) % 1000000000), 9, '0', STR_PAD_LEFT);

        return ['09'.$digits, '+989'.$digits];
    }

    private function requestCode(string $phone)
    {
        return $this->postJson('/v1/auth/phone/request', ['phone' => $phone]);
    }

    private function verify(string $phone, string $code)
    {
        return $this->postJson('/v1/auth/phone/verify', ['phone' => $phone, 'code' => $code]);
    }

    private function skipCooldown(string $e164): void
    {
        DB::table('otp_challenges')->where('phone', $e164)->update(['created_at' => now()->subMinutes(5)->format('Y-m-d H:i:s.u')]);
    }

    // ---------------------------------------------------------------- phone

    public function test_phone_sign_in_creates_the_account_on_first_use_and_finds_it_afterwards(): void
    {
        [$local, $e164] = $this->newPhone();
        $this->requestCode($local)->assertNoContent();
        $code = TestIdentity::lastCode($e164);
        $this->assertMatchesRegularExpression('/^\d{6}$/', $code);

        // the reader may type the number differently and use Persian digits for the code
        $persian = strtr($code, array_combine(str_split('0123456789'), mb_str_split('۰۱۲۳۴۵۶۷۸۹')));
        $first = $this->verify($e164, $persian)->assertOk()->assertJsonStructure(['accessToken', 'refreshToken'])->json();
        $userId = $first['user']['id'];
        $this->assertNotEmpty($first['user']['username']);
        $this->getJson('/v1/me', ['Authorization' => 'Bearer '.$first['accessToken']])->assertOk()->assertJsonPath('id', $userId);

        $this->skipCooldown($e164);
        $this->requestCode($e164)->assertNoContent();
        $this->verify($local, TestIdentity::lastCode($e164))->assertOk()->assertJsonPath('user.id', $userId);
    }

    public function test_a_code_works_once_only(): void
    {
        [$local, $e164] = $this->newPhone();
        $this->requestCode($local)->assertNoContent();
        $code = TestIdentity::lastCode($e164);
        $this->verify($local, $code)->assertOk();
        $this->verify($local, $code)->assertUnauthorized()->assertJsonPath('code', 'INVALID_CODE');
    }

    public function test_asking_again_too_soon_is_refused(): void
    {
        [$local] = $this->newPhone();
        $this->requestCode($local)->assertNoContent();
        $this->requestCode($local)->assertStatus(429)->assertJsonPath('code', 'OTP_TOO_SOON');
    }

    public function test_daily_limit_stops_sms_bombing(): void
    {
        [$local, $e164] = $this->newPhone();
        for ($i = 0; $i < 10; $i++) {
            DB::table('otp_challenges')->insert([
                'id' => (string) \Illuminate\Support\Str::uuid(), 'phone' => $e164, 'code_hash' => 'x', 'attempts' => 0,
                'created_at' => now()->subHours(2)->format('Y-m-d H:i:s.u'), 'expires_at' => now()->subHours(2)->format('Y-m-d H:i:s.u'),
            ]);
        }
        $this->requestCode($local)->assertStatus(429)->assertJsonPath('code', 'OTP_DAILY_LIMIT');
    }

    public function test_guessing_is_stopped_after_a_few_attempts(): void
    {
        [$local, $e164] = $this->newPhone();
        $this->requestCode($local)->assertNoContent();
        $code = TestIdentity::lastCode($e164);
        $wrong = $code === '111111' ? '222222' : '111111';
        for ($i = 0; $i < 5; $i++) {
            $this->verify($local, $wrong)->assertUnauthorized()->assertJsonPath('code', 'INVALID_CODE');
        }
        $this->verify($local, $wrong)->assertStatus(429)->assertJsonPath('code', 'OTP_TOO_MANY_ATTEMPTS');
        // the burned code cannot be used any more, not even the right one
        $this->verify($local, $code)->assertUnauthorized();
    }

    public function test_an_expired_code_is_rejected(): void
    {
        [$local, $e164] = $this->newPhone();
        $this->requestCode($local)->assertNoContent();
        DB::table('otp_challenges')->where('phone', $e164)->update(['expires_at' => now()->subSecond()->format('Y-m-d H:i:s.u')]);
        $this->verify($local, TestIdentity::lastCode($e164))->assertUnauthorized();
    }

    public function test_invalid_numbers_and_codes_are_rejected_without_touching_the_gateway(): void
    {
        $this->requestCode('12345')->assertStatus(422)->assertJsonPath('code', 'INVALID_PHONE');
        $this->requestCode('not a number')->assertStatus(422);
        $this->verify('09123456789', 'abc')->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
    }

    public function test_an_undelivered_code_does_not_start_the_cooldown(): void
    {
        [$local] = $this->newPhone();
        TestIdentity::$smsDown = true;
        $this->requestCode($local)->assertStatus(502)->assertJsonPath('code', 'SMS_UNAVAILABLE');
        TestIdentity::$smsDown = false;
        $this->requestCode($local)->assertNoContent();
    }

    public function test_stored_codes_are_hashed(): void
    {
        [$local, $e164] = $this->newPhone();
        $this->requestCode($local)->assertNoContent();
        $stored = DB::table('otp_challenges')->where('phone', $e164)->value('code_hash');
        $this->assertSame(64, strlen($stored));
        $this->assertStringNotContainsString(TestIdentity::lastCode($e164), $stored);
    }

    // ---------------------------------------------------------------- OpenID Connect

    private function oidc(string $provider, string $token, ?string $nonce = null)
    {
        return $this->postJson('/v1/auth/oidc', ['provider' => $provider, 'idToken' => $token] + ($nonce === null ? [] : ['nonce' => $nonce]));
    }

    public function test_oidc_creates_an_account_and_recognises_it_next_time(): void
    {
        $sub = self::unique('sub');
        $email = self::unique('oidc').'@example.com';
        $first = $this->oidc('testidp', TestIdentity::idToken($sub, $email, true, 'test-client', ['name' => 'Reader One']))->assertOk()->assertJsonStructure(['accessToken'])->json();
        $second = $this->oidc('testidp', TestIdentity::idToken($sub, $email, true, 'test-client'))->assertOk()->json();
        $this->assertSame($first['user']['id'], $second['user']['id']);
        $this->assertSame('Reader One', $first['user']['displayName']);
    }

    public function test_oidc_joins_an_existing_account_by_verified_email_only(): void
    {
        $existing = $this->register();
        $viaVerified = $this->oidc('testidp', TestIdentity::idToken(self::unique('s'), $existing->email, true, 'test-client'))->assertOk()->json('user.id');
        $this->assertSame($existing->userId, $viaVerified);

        // an e-mail the provider did not verify must never take over somebody's account
        $victim = $this->register();
        $viaUnverified = $this->oidc('testidp', TestIdentity::idToken(self::unique('s'), $victim->email, false, 'test-client'))->assertOk()->json('user.id');
        $this->assertNotSame($victim->userId, $viaUnverified);
    }

    public function test_oidc_works_without_an_email_claim(): void
    {
        $this->oidc('testidp', TestIdentity::idToken(self::unique('s'), null, false, 'test-client'))->assertOk();
    }

    public function test_oidc_rejects_bad_tokens(): void
    {
        $good = TestIdentity::idToken(self::unique('s'), null, false, 'test-client', ['nonce' => 'n-1']);
        $this->oidc('testidp', TestIdentity::idToken(self::unique('s'), null, false, 'someone-elses-app'))->assertUnauthorized()->assertJsonPath('code', 'INVALID_ID_TOKEN');
        $this->oidc('testidp', TestIdentity::idToken(self::unique('s'), null, false, 'test-client', ['iss' => 'https://evil.example']))->assertUnauthorized();
        $this->oidc('testidp', TestIdentity::idToken(self::unique('s'), null, false, 'test-client', ['exp' => time() - 3600]))->assertUnauthorized();
        $this->oidc('testidp', substr($good, 0, -4).'AAAA')->assertUnauthorized();
        $this->oidc('testidp', 'not.a.jwt')->assertUnauthorized();
        $this->oidc('testidp', $good, 'other-nonce')->assertUnauthorized();
        $this->oidc('testidp', $good, 'n-1')->assertOk();
    }

    public function test_oidc_rejects_unknown_providers(): void
    {
        $this->oidc('nope', TestIdentity::idToken('s', null, false, 'test-client'))->assertNotFound()->assertJsonPath('code', 'UNKNOWN_PROVIDER');
    }

    // ---------------------------------------------------------------- config

    public function test_config_is_public_and_says_login_is_optional_by_default(): void
    {
        $this->getJson('/v1/config')->assertOk()
            ->assertJsonPath('loginRequired', false)->assertJsonPath('loginMethods.phone', true)
            ->assertJsonPath('loginMethods.password', true)->assertJsonPath('loginMethods.oidc', true)
            ->assertJsonPath('oidcProviders.0.id', 'testidp')->assertJsonPath('oidcProviders.0.clientId', 'test-client')
            ->assertJsonPath('oidcProviders.0.scopes.0', 'openid')->assertJsonPath('analyticsEnabled', true);
    }

    // ---------------------------------------------------------------- free books without an account

    public function test_free_books_are_open_to_anonymous_readers_but_nothing_else_is(): void
    {
        $admin = $this->registerAdmin();
        $free = $this->publishedBook($admin, self::unique('Free'), 0, self::samplePdf(2048), 1)['id'];
        $paid = $this->publishedBook($admin, self::unique('Paid'), 5000, self::samplePdf(2048), 0)['id'];
        $draft = $this->adminCreateBook($admin, self::unique('Draft'), 0)['id'];
        $this->adminUploadPdf($admin, $draft, self::samplePdf(1024));

        $this->get("/v1/books/$free/content")->assertOk();
        $this->getJson("/v1/books/$free/audio")->assertOk()->assertJsonMissingPath('progress');
        $stream = parse_url($this->getJson("/v1/books/$free/audio")->json('tracks.0.streamUrl'), PHP_URL_PATH);
        $this->get($stream)->assertOk();

        $this->getJson("/v1/books/$paid/content")->assertUnauthorized();
        $this->getJson("/v1/books/$draft/content")->assertNotFound();
        $this->getJson("/v1/books/$free/audio/progress")->assertUnauthorized();

        $reader = $this->register();
        $this->getJson("/v1/books/$paid/content", $this->h($reader))->assertForbidden();
        $this->get("/v1/books/$free/content", $this->h($reader))->assertOk();
    }

    public function test_free_book_details_carry_the_checksum_but_paid_ones_do_not(): void
    {
        $admin = $this->registerAdmin();
        $pdf = self::samplePdf(2048);
        $free = $this->publishedBook($admin, self::unique('FreeSum'), 0, $pdf, 0)['id'];
        $paid = $this->publishedBook($admin, self::unique('PaidSum'), 5000, self::samplePdf(2048), 0)['id'];
        $detail = $this->getJson("/v1/books/$free")->assertOk()->json();
        $this->assertSame(2048, $detail['pdfSizeBytes']);
        $this->assertSame(hash('sha256', $pdf), $detail['pdfSha256']);
        $this->getJson("/v1/books/$paid")->assertOk()->assertJsonMissingPath('pdfSha256')->assertJsonMissingPath('pdfSizeBytes');
    }

    public function test_free_books_need_an_account_when_login_is_required(): void
    {
        $admin = $this->registerAdmin();
        $free = $this->publishedBook($admin, self::unique('Free'), 0, self::samplePdf(1024), 0)['id'];
        config(['varagh.auth.login_required' => true]);
        $this->getJson("/v1/books/$free/content")->assertUnauthorized();
        $this->get("/v1/books/$free/content", $this->h($admin))->assertOk();
        $this->getJson('/v1/config')->assertJsonPath('loginRequired', true);
    }

    public function test_disabled_methods_answer_not_found_and_are_absent_from_the_config(): void
    {
        config(['varagh.auth.phone_login_enabled' => false, 'varagh.auth.oidc_login_enabled' => false, 'varagh.auth.password_login_enabled' => false]);
        $this->getJson('/v1/config')->assertOk()->assertJsonPath('loginMethods.phone', false)->assertJsonPath('loginMethods.oidc', false)
            ->assertJsonPath('loginMethods.password', false)->assertJsonPath('oidcProviders', []);
        $this->requestCode('09123456789')->assertNotFound()->assertJsonPath('code', 'LOGIN_METHOD_DISABLED');
        $this->oidc('testidp', 'x.y.z')->assertNotFound()->assertJsonPath('code', 'LOGIN_METHOD_DISABLED');
        $this->postJson('/v1/auth/login', ['email' => 'a@example.com', 'password' => 'whatever123'])->assertNotFound()->assertJsonPath('code', 'LOGIN_METHOD_DISABLED');
    }
}
