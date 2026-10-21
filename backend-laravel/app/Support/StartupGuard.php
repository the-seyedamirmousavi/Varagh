<?php

namespace App\Support;

use Illuminate\Support\Facades\Log;

/** Refuses to boot in production with settings that would be unsafe there. */
final class StartupGuard
{
    /**
     * Sign-in methods that are switched on but not fully configured (phone sign-in without a real SMS gateway, an OpenID
     * provider without an https issuer) are turned OFF with a warning in the log instead of keeping the whole site from
     * starting: the rest of the server works without them. Only unsafe settings (sandbox payments, a half-set
     * payment gateway, a weak admin password) still refuse to start.
     */
    public static function switchOffIncompleteLogins(bool $production): void
    {
        if (! $production) {
            return;
        }
        $auth = (array) config('varagh.auth');
        $sms = (array) ($auth['sms'] ?? []);
        $gateway = (array) ($sms['kavenegar'] ?? []);
        if (! empty($auth['phone_login_enabled']) && (strtoupper((string) ($sms['provider'] ?? '')) !== 'KAVENEGAR'
            || strlen((string) ($sms['pepper'] ?? '')) < 16 || ($gateway['api_key'] ?? '') === '' || ($gateway['template'] ?? '') === '')) {
            config(['varagh.auth.phone_login_enabled' => false]);
            Log::warning('Phone sign-in was switched off: it needs VARAGH_SMS_PROVIDER=KAVENEGAR with VARAGH_KAVENEGAR_API_KEY, VARAGH_KAVENEGAR_TEMPLATE and a VARAGH_SMS_PEPPER of 16+ characters.');
        }
        if (! empty($auth['oidc_login_enabled'])) {
            foreach ((array) ($auth['oidc_providers'] ?? []) as $p) {
                if (! str_starts_with((string) ($p['issuer'] ?? ''), 'https://') || empty($p['client_ids'])) {
                    config(['varagh.auth.oidc_login_enabled' => false]);
                    Log::warning("OpenID sign-in was switched off: provider '".($p['id'] ?? '?')."' needs an https issuer and at least one client id.");
                    break;
                }
            }
        }
    }

    /** @param  array<string, mixed>  $v  the "varagh" configuration */
    public static function check(array $v, bool $production): void
    {
        if (! $production) {
            return;
        }
        if ($v['payment']['sandbox']['enabled']) {
            throw new SetupException('The sandbox payment provider must be disabled in production');
        }
        if ($v['public_base_url'] !== '' && ! str_starts_with($v['public_base_url'], 'https://')) {
            throw new SetupException('VARAGH_PUBLIC_BASE_URL must be an https:// URL in production');
        }
        if ($v['payment']['zarinpal']['enabled'] && $v['payment']['zarinpal']['merchant_id'] === '') {
            throw new SetupException('Zarinpal is enabled but VARAGH_ZARINPAL_MERCHANT_ID is empty');
        }
        $auth = $v['auth'];
        if ($auth['phone_login_enabled']) {
            if (strtoupper($auth['sms']['provider']) !== 'KAVENEGAR') {
                throw new SetupException('Phone sign-in is enabled but VARAGH_SMS_PROVIDER is not a real gateway '
                    .'(the LOG provider prints codes in the server log); set KAVENEGAR or disable phone sign-in');
            }
            if (strlen($auth['sms']['pepper']) < 16) {
                throw new SetupException('VARAGH_SMS_PEPPER must be a secret of at least 16 characters');
            }
            if ($auth['sms']['kavenegar']['api_key'] === '' || $auth['sms']['kavenegar']['template'] === '') {
                throw new SetupException('Kavenegar needs VARAGH_KAVENEGAR_API_KEY and VARAGH_KAVENEGAR_TEMPLATE');
            }
        }
        if ($auth['oidc_login_enabled']) {
            foreach ($auth['oidc_providers'] as $p) {
                if (! str_starts_with((string) ($p['issuer'] ?? ''), 'https://') || empty($p['client_ids'])) {
                    throw new SetupException("OIDC provider '".($p['id'] ?? '?')."' needs an https issuer and at least one client id");
                }
            }
        }
        $pw = $v['admin']['bootstrap_password'];
        if ($pw !== '' && strlen($pw) < 12) {
            throw new SetupException('VARAGH_ADMIN_PASSWORD must be at least 12 characters');
        }
    }
}
