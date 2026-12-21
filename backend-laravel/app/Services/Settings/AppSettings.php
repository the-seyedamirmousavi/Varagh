<?php

namespace App\Services\Settings;

use App\Services\AuditService;
use App\Support\ApiException;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * What the admin chose in the panel for the app: how readers sign in (Google, phone number and SMS code, or both)
 * and which ways of paying for gold are offered (the bank gateway, crypto). The choices are laid over the server's
 * configuration at the start of every request, so everything that already reads config('varagh.…') follows them,
 * and the app shows only what GET /v1/config and GET /v1/premium say is on. Nothing chosen yet: the .env applies.
 */
class AppSettings
{
    public const GOOGLE = 'GOOGLE';
    public const PHONE = 'PHONE';
    public const BOTH = 'BOTH';

    private const KEYS = ['login_mode', 'password_login', 'pay_card', 'pay_crypto', 'terms_fa', 'terms_en', 'sep'];

    /** @return array<string, mixed> the stored choices (only those made) */
    public static function stored(): array
    {
        try {
            if (! Schema::hasTable('app_settings')) {
                return [];
            }

            return DB::table('app_settings')->whereIn('key', self::KEYS)->pluck('value', 'key')
                ->map(fn ($v) => json_decode((string) $v, true))->all();
        } catch (Throwable) {
            return []; // no database yet (first run): the configuration applies
        }
    }

    /** Lays the stored choices over config('varagh'); called once per request, before the startup checks. */
    public static function apply(): void
    {
        $s = self::stored();
        $sep = $s['sep'] ?? [];
        config([
            'varagh.sep.enabled' => (bool) ($sep['enabled'] ?? false),
            'varagh.sep.terminal' => (int) ($sep['terminal'] ?? 0),
            'varagh.sep.expiry' => (int) ($sep['expiry'] ?? 20),
        ]);
        if (isset($s['login_mode']) && in_array($s['login_mode'], [self::GOOGLE, self::PHONE, self::BOTH], true)) {
            config([
                'varagh.auth.oidc_login_enabled' => $s['login_mode'] !== self::PHONE,
                'varagh.auth.phone_login_enabled' => $s['login_mode'] !== self::GOOGLE,
            ]);
        }
        if (array_key_exists('password_login', $s)) {
            config(['varagh.auth.password_login_enabled' => (bool) $s['password_login']]);
        }
        if (array_key_exists('pay_card', $s) || array_key_exists('pay_crypto', $s)) {
            $card = (bool) ($s['pay_card'] ?? config('varagh.premium.card_enabled', true));
            $crypto = (bool) ($s['pay_crypto'] ?? config('varagh.premium.crypto_visible'));
            config([
                'varagh.premium.card_enabled' => $card,
                'varagh.premium.crypto_visible' => $crypto,
                'varagh.premium.purchase_enabled' => $card || $crypto,
            ]);
        }
    }

    /**
     * The panel's form: [$loginMode] GOOGLE, PHONE or BOTH; e-mail and password sign-in on or off; the bank gateway
     * and crypto on or off. Saved, recorded in the audit log, and in force at once.
     */
    public static function save(string $adminId, string $loginMode, bool $passwordLogin, bool $payCard, bool $payCrypto): void
    {
        $loginMode = strtoupper($loginMode);
        if (! in_array($loginMode, [self::GOOGLE, self::PHONE, self::BOTH], true)) {
            throw ApiException::invalid('INVALID_LOGIN_MODE', 'login mode must be GOOGLE, PHONE or BOTH');
        }
        $values = ['login_mode' => $loginMode, 'password_login' => $passwordLogin, 'pay_card' => $payCard, 'pay_crypto' => $payCrypto];
        $now = Carbon::now()->format('Y-m-d H:i:s.u');
        DB::transaction(function () use ($values, $now) {
            foreach ($values as $key => $value) {
                DB::table('app_settings')->updateOrInsert(['key' => $key], ['value' => json_encode($value), 'updated_at' => $now]);
            }
        });
        app(AuditService::class)->admin($adminId, 'APP_SETTINGS_SAVED', 'AppSettings', null,
            "login={$loginMode} password=".($passwordLogin ? 'on' : 'off').' card='.($payCard ? 'on' : 'off').' crypto='.($payCrypto ? 'on' : 'off'));
        self::apply();
    }

    public static function saveTerms(string $adminId, string $fa, string $en): void
    {
        DB::transaction(function () use ($fa, $en) {
            foreach (['terms_fa' => $fa, 'terms_en' => $en] as $key => $text) {
                DB::table('app_settings')->updateOrInsert(['key' => $key], [
                    'value' => json_encode(trim($text), JSON_THROW_ON_ERROR),
                    'updated_at' => Carbon::now()->format('Y-m-d H:i:s.u'),
                ]);
            }
        });
        app(AuditService::class)->admin($adminId, 'TERMS_SAVED', 'AppSettings', null, 'Terms of use updated');
    }

    public static function saveSep(string $adminId, bool $enabled, ?int $terminal, int $expiry): void
    {
        DB::table('app_settings')->updateOrInsert(['key' => 'sep'], [
            'value' => json_encode(compact('enabled', 'terminal', 'expiry'), JSON_THROW_ON_ERROR),
            'updated_at' => Carbon::now()->format('Y-m-d H:i:s.u'),
        ]);
        app(AuditService::class)->admin($adminId, 'SEP_SETTINGS_SAVED', 'AppSettings', null, $enabled ? 'Enabled' : 'Disabled');
        self::apply();
    }

    public static function terms(): ?array
    {
        $settings = self::stored();
        $fa = $settings['terms_fa'] ?? '';
        $en = $settings['terms_en'] ?? '';
        if ($fa === '' && $en === '') {
            return null;
        }

        return ['fa' => $fa, 'en' => $en, 'version' => hash('sha256', json_encode([$fa, $en], JSON_THROW_ON_ERROR))];
    }

    /** The sign-in choice in force (from the panel, or what the configuration amounts to). */
    public static function loginMode(): string
    {
        $google = (bool) config('varagh.auth.oidc_login_enabled');
        $phone = (bool) config('varagh.auth.phone_login_enabled');

        return match (true) {
            $google && $phone => self::BOTH,
            $phone => self::PHONE,
            default => self::GOOGLE,
        };
    }
}
