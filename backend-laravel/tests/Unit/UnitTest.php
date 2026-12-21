<?php

namespace Tests\Unit;

use App\Services\Commerce\Payment\SandboxPaymentProvider;
use App\Services\Commerce\Payment\ZarinpalPaymentProvider;
use App\Services\Media\ContentSniffer;
use App\Services\PhoneNumbers;
use App\Services\Security\JwtService;
use App\Services\Sms\KavenegarSmsSender;
use App\Services\Sms\SmsException;
use App\Services\Sms\SmsIrSmsSender;
use App\Support\StartupGuard;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

class UnitTest extends TestCase
{
    public function test_phone_numbers_are_normalised_to_e164(): void
    {
        foreach (['09123456789', '9123456789', '989123456789', '+989123456789', '00989123456789', '0912 345 6789', '0912-345-6789',
            '۰۹۱۲۳۴۵۶۷۸۹', '٠٩١٢٣٤٥٦٧٨٩'] as $input) {
            $this->assertSame('+989123456789', PhoneNumbers::normalize($input), $input);
        }
        $this->assertSame('+14155552671', PhoneNumbers::normalize('+1 (415) 555-2671'));
        foreach (['12345', '0812345678', 'abc', '', '+98812345678', '0912345678'] as $bad) {
            $this->assertNull(PhoneNumbers::normalize($bad), $bad);
        }
        $this->assertSame('****6789', PhoneNumbers::masked('+989123456789'));
    }

    public function test_content_sniffer_identifies_files_by_their_bytes(): void
    {
        $this->assertSame('PDF', ContentSniffer::sniff("%PDF-1.7\n..."));
        $this->assertSame('PNG', ContentSniffer::sniff(self::samplePngBytes()));
        $this->assertSame('JPEG', ContentSniffer::sniff("\xFF\xD8\xFF\xE0abcd"));
        $this->assertSame('MP3', ContentSniffer::sniff('ID3'."\x03\x00\x00\x00"));
        $this->assertSame('FLAC', ContentSniffer::sniff('fLaC'."\x00\x00"));
        $this->assertSame('WAV', ContentSniffer::sniff('RIFF'."\x00\x00\x00\x00".'WAVEfmt '));
        $this->assertNull(ContentSniffer::sniff('MZ'.str_repeat("\0", 100)));
        $this->assertNull(ContentSniffer::sniff('ab'));
    }

    private static function samplePngBytes(): string
    {
        return "\x89PNG\r\n\x1a\n\x00\x00\x00\x00IEND";
    }

    public function test_jwt_secret_rules(): void
    {
        $this->expectException(RuntimeException::class);
        JwtService::resolveSecret('', true);
    }

    public function test_short_jwt_secrets_are_refused_everywhere(): void
    {
        $this->expectException(RuntimeException::class);
        JwtService::resolveSecret('too-short', false);
    }

    public function test_dev_jwt_secret_falls_back_to_a_stable_derived_key(): void
    {
        $this->assertSame(JwtService::resolveSecret('', false), JwtService::resolveSecret('', false));
    }

    public function test_tokens_roundtrip_and_tampering_is_detected(): void
    {
        $jwt = app(JwtService::class);
        $id = (string) \Illuminate\Support\Str::uuid();
        $token = $jwt->issueAccessToken($id, ['USER', 'ADMIN']);
        $claims = $jwt->verify($token);
        $this->assertSame($id, $claims['sub']);
        $this->assertSame(['ADMIN', 'USER'], $claims['roles']);
        $this->assertNull($jwt->verify(substr($token, 0, -3).'abc'));
        $this->assertNull($jwt->verify('garbage'));
    }

    // ---------------------------------------------------------------- payment providers

    public function test_sandbox_never_trusts_callback_parameters(): void
    {
        config(['varagh.payment.sandbox.enabled' => true]);
        $p = new SandboxPaymentProvider();
        $init = $p->initiate(['orderId' => 'o', 'transactionId' => 't', 'amount' => 1000, 'currency' => 'IRR', 'description' => 'x', 'callbackUrl' => 'http://x/cb']);
        $this->assertSame('PENDING', $p->verify($init['reference'], 1000, 'IRR')['outcome']);
        $p->complete($init['reference'], true);
        $this->assertSame('FAILED', $p->verify($init['reference'], 999, 'IRR')['outcome'], 'amount mismatch');
        $ok = $p->verify($init['reference'], 1000, 'IRR');
        $this->assertSame('SUCCEEDED', $ok['outcome']);
        $this->assertNotEmpty($ok['paymentId']);
        $this->assertSame('FAILED', $p->verify('SBX-unknown', 1000, 'IRR')['outcome']);
    }

    public function test_zarinpal_requests_and_verifies_server_side(): void
    {
        config(['varagh.payment.zarinpal.enabled' => true, 'varagh.payment.zarinpal.merchant_id' => 'm-1']);
        $p = new ZarinpalPaymentProvider();
        $this->assertTrue($p->isEnabled());
        $this->assertTrue($p->supportsCurrency('IRR'));
        $this->assertFalse($p->supportsCurrency('USD'));

        Http::fake([
            'payment.zarinpal.com/pg/v4/payment/request.json' => Http::response(['data' => ['code' => 100, 'authority' => 'A0000000000000000000000000000000001'], 'errors' => []]),
            'payment.zarinpal.com/pg/v4/payment/verify.json' => Http::sequence()
                ->push(['data' => ['code' => 100, 'ref_id' => 12345], 'errors' => []])
                ->push(['data' => [], 'errors' => ['code' => -50]])
                ->push(['data' => ['code' => 101, 'ref_id' => 777], 'errors' => []])
                ->pushStatus(500),
        ]);
        $init = $p->initiate(['orderId' => 'o', 'transactionId' => 't', 'amount' => 5000, 'currency' => 'IRR', 'description' => 'Book', 'callbackUrl' => 'http://x/cb']);
        $this->assertSame('A0000000000000000000000000000000001', $init['reference']);
        $this->assertSame('https://payment.zarinpal.com/pg/StartPay/A0000000000000000000000000000000001', $init['paymentUrl']);
        Http::assertSent(fn ($r) => str_contains($r->url(), 'request.json') && $r['merchant_id'] === 'm-1' && $r['amount'] === 5000);

        $this->assertSame(['outcome' => 'SUCCEEDED', 'paymentId' => '12345', 'reason' => null], $p->verify('A1', 5000, 'IRR'));
        $this->assertSame('FAILED', $p->verify('A1', 5000, 'IRR')['outcome']);
        $this->assertSame('777', $p->verify('A1', 5000, 'IRR')['paymentId']); // 101 = already verified
        $this->assertSame('PENDING', $p->verify('A1', 5000, 'IRR')['outcome'], 'gateway trouble is not a verdict');

        $this->assertSame('authority-1', $p->extractReference(['Authority' => 'authority-1', 'Status' => 'OK']));
        $this->assertTrue($p->isCancelled(['Status' => 'NOK']));
        $this->assertFalse($p->isCancelled(['Status' => 'OK']));
    }

    public function test_kavenegar_sends_the_code_with_the_template(): void
    {
        config(['varagh.auth.sms.kavenegar.api_key' => 'KEY123', 'varagh.auth.sms.kavenegar.template' => 'verify']);
        Http::fake(['api.kavenegar.com/*' => Http::sequence()
            ->push(['return' => ['status' => 200, 'message' => 'تایید شد']])
            ->push(['return' => ['status' => 418]])
            ->pushStatus(500)]);
        $sender = new KavenegarSmsSender();
        $sender->sendCode('+989123456789', '123456');
        Http::assertSent(fn ($r) => str_starts_with($r->url(), 'https://api.kavenegar.com/v1/KEY123/verify/lookup.json')
            && $r['receptor'] === '09123456789' && $r['token'] === '123456' && $r['template'] === 'verify');
        try {
            $sender->sendCode('+989123456789', '123456');
            $this->fail('a rejected message must raise');
        } catch (SmsException $e) {
            $this->assertStringNotContainsString('KEY123', $e->getMessage());
        }
        $this->expectException(SmsException::class);
        $sender->sendCode('+989123456789', '123456');
    }

    public function test_smsir_sends_the_code_through_the_verify_template(): void
    {
        config(['varagh.auth.sms.smsir.api_key' => 'KEY123', 'varagh.auth.sms.smsir.template_id' => '100001']);
        Http::fake(['api.sms.ir/*' => Http::sequence()
            ->push(['status' => 1, 'message' => 'موفق', 'data' => ['messageId' => 1, 'cost' => 1]])
            ->push(['status' => 104, 'message' => 'invalid template'])
            ->pushStatus(500)]);
        $sender = new SmsIrSmsSender();
        $sender->sendCode('+989123456789', '123456');
        Http::assertSent(fn ($r) => $r->url() === 'https://api.sms.ir/v1/send/verify'
            && $r->hasHeader('X-API-KEY', 'KEY123')
            && $r['mobile'] === '09123456789' && $r['templateId'] === 100001
            && $r['parameters'] === [['name' => 'CODE', 'value' => '123456']]);
        try {
            $sender->sendCode('+989123456789', '123456');
            $this->fail('a rejected message must raise');
        } catch (SmsException $e) {
            $this->assertStringNotContainsString('KEY123', $e->getMessage());
        }
        $this->expectException(SmsException::class);
        $sender->sendCode('+989123456789', '123456');
    }

    public function test_smsir_refuses_foreign_numbers_without_calling_the_gateway(): void
    {
        config(['varagh.auth.sms.smsir.api_key' => 'KEY123', 'varagh.auth.sms.smsir.template_id' => '100001']);
        Http::fake();
        try {
            (new SmsIrSmsSender())->sendCode('+14155550123', '123456');
            $this->fail('a foreign number must raise');
        } catch (SmsException) {
            Http::assertNothingSent();
        }
    }

    // ---------------------------------------------------------------- production guard

    private function guardConfig(array $override = []): array
    {
        $base = config('varagh');
        $base['public_base_url'] = 'https://x';
        $base['payment']['sandbox']['enabled'] = false;
        $base['auth']['phone_login_enabled'] = false;
        $base['auth']['oidc_providers'] = [];

        return array_replace_recursive($base, $override);
    }

    public function test_production_switches_off_logins_that_are_not_fully_configured_instead_of_refusing_to_start(): void
    {
        config(['varagh.public_base_url' => 'https://x', 'varagh.payment.sandbox.enabled' => false, 'varagh.payment.zarinpal.enabled' => false, 'varagh.admin.bootstrap_password' => '',
            'varagh.auth.phone_login_enabled' => true, 'varagh.auth.oidc_login_enabled' => true,
            'varagh.auth.oidc_providers' => [['id' => 'g', 'issuer' => 'http://insecure', 'client_ids' => []]]]);
        StartupGuard::switchOffIncompleteLogins(false); // development leaves everything alone
        $this->assertTrue(config('varagh.auth.phone_login_enabled'));

        StartupGuard::switchOffIncompleteLogins(true);
        $this->assertFalse(config('varagh.auth.phone_login_enabled'));
        $this->assertFalse(config('varagh.auth.oidc_login_enabled'));
        StartupGuard::check(config('varagh'), true); // and now the site would start (the sandbox/https rules are separate)
    }

    public function test_a_complete_phone_login_stays_on(): void
    {
        config(['varagh.public_base_url' => 'https://x', 'varagh.payment.sandbox.enabled' => false, 'varagh.auth.oidc_providers' => [], 'varagh.auth.phone_login_enabled' => true,
            'varagh.auth.sms' => ['provider' => 'KAVENEGAR', 'pepper' => 'a-long-enough-secret-value', 'kavenegar' => ['api_key' => 'k', 'template' => 'verify']]]);
        StartupGuard::switchOffIncompleteLogins(true);
        $this->assertTrue(config('varagh.auth.phone_login_enabled'));

        // sms.ir needs its key and template id; without the id the login is switched off again.
        config(['varagh.auth.sms' => ['provider' => 'SMSIR', 'pepper' => 'a-long-enough-secret-value', 'smsir' => ['api_key' => 'k', 'template_id' => '']]]);
        StartupGuard::switchOffIncompleteLogins(true);
        $this->assertFalse(config('varagh.auth.phone_login_enabled'));
        config(['varagh.auth.phone_login_enabled' => true, 'varagh.auth.sms.smsir.template_id' => '100001']);
        StartupGuard::switchOffIncompleteLogins(true);
        $this->assertTrue(config('varagh.auth.phone_login_enabled'));
    }

    public function test_production_refuses_unsafe_configuration(): void
    {
        $refused = function (array $override, string $needle) {
            try {
                StartupGuard::check($this->guardConfig($override), true);
                $this->fail("expected a refusal mentioning $needle");
            } catch (RuntimeException $e) {
                $this->assertStringContainsString($needle, $e->getMessage());
            }
        };
        $refused(['payment' => ['sandbox' => ['enabled' => true]]], 'sandbox');
        $refused(['public_base_url' => 'http://x'], 'https');
        $refused(['payment' => ['zarinpal' => ['enabled' => true, 'merchant_id' => '']]], 'MERCHANT');
        // Phone sign-in on without a real SMS gateway would print codes in the log: refused.
        $refused(['auth' => ['phone_login_enabled' => true]], 'VARAGH_SMS_PROVIDER');
        $refused(['auth' => ['phone_login_enabled' => true, 'sms' => ['provider' => 'KAVENEGAR', 'pepper' => 'short']]], 'PEPPER');
        $refused(['auth' => ['phone_login_enabled' => true, 'sms' => ['provider' => 'KAVENEGAR', 'pepper' => 'a-long-enough-secret-value']]], 'KAVENEGAR_API_KEY');
        $refused(['admin' => ['bootstrap_password' => 'short']], 'ADMIN_PASSWORD');

        StartupGuard::check($this->guardConfig(), true); // phone sign-in off: a safe config boots
        StartupGuard::check($this->guardConfig(['auth' => ['phone_login_enabled' => true, 'sms' => [
            'provider' => 'KAVENEGAR', 'pepper' => 'a-long-enough-secret-value', 'kavenegar' => ['api_key' => 'k', 'template' => 'verify']]]]), true);
        StartupGuard::check($this->guardConfig(['payment' => ['sandbox' => ['enabled' => true]]]), false); // dev is unrestricted
        $this->addToAssertionCount(1);
    }
}
