<?php

namespace App\Support;

use RuntimeException;

/** Refuses to boot in production with settings that would be unsafe there. */
final class StartupGuard
{
    /** @param  array<string, mixed>  $v  the "varagh" configuration */
    public static function check(array $v, bool $production): void
    {
        if (! $production) {
            return;
        }
        if ($v['payment']['sandbox']['enabled']) {
            throw new RuntimeException('The sandbox payment provider must be disabled in production');
        }
        if ($v['public_base_url'] !== '' && ! str_starts_with($v['public_base_url'], 'https://')) {
            throw new RuntimeException('VARAGH_PUBLIC_BASE_URL must be an https:// URL in production');
        }
        if ($v['payment']['zarinpal']['enabled'] && $v['payment']['zarinpal']['merchant_id'] === '') {
            throw new RuntimeException('Zarinpal is enabled but VARAGH_ZARINPAL_MERCHANT_ID is empty');
        }
        $auth = $v['auth'];
        if ($auth['phone_login_enabled']) {
            if (strtoupper($auth['sms']['provider']) !== 'KAVENEGAR') {
                throw new RuntimeException('Phone sign-in is enabled but VARAGH_SMS_PROVIDER is not a real gateway '
                    .'(the LOG provider prints codes in the server log); set KAVENEGAR or disable phone sign-in');
            }
            if (strlen($auth['sms']['pepper']) < 16) {
                throw new RuntimeException('VARAGH_SMS_PEPPER must be a secret of at least 16 characters');
            }
            if ($auth['sms']['kavenegar']['api_key'] === '' || $auth['sms']['kavenegar']['template'] === '') {
                throw new RuntimeException('Kavenegar needs VARAGH_KAVENEGAR_API_KEY and VARAGH_KAVENEGAR_TEMPLATE');
            }
        }
        if ($auth['oidc_login_enabled']) {
            foreach ($auth['oidc_providers'] as $p) {
                if (! str_starts_with((string) ($p['issuer'] ?? ''), 'https://') || empty($p['client_ids'])) {
                    throw new RuntimeException("OIDC provider '".($p['id'] ?? '?')."' needs an https issuer and at least one client id");
                }
            }
        }
        $pw = $v['admin']['bootstrap_password'];
        if ($pw !== '' && strlen($pw) < 12) {
            throw new RuntimeException('VARAGH_ADMIN_PASSWORD must be at least 12 characters');
        }
    }
}
