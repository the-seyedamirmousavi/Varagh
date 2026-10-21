<?php

/*
 * Every tunable of the Varagh server. Secrets come from environment variables (.env.example lists them);
 * nothing here is a production-usable secret.
 */

$oidcProviders = [];
// Providers are declared as JSON so a deployment needs no code change:
// VARAGH_OIDC_PROVIDERS='[{"id":"google","name":"Google","issuer":"https://accounts.google.com","client_ids":["...apps.googleusercontent.com"]}]'
if (($raw = env('VARAGH_OIDC_PROVIDERS')) !== null && $raw !== '') {
    $decoded = json_decode($raw, true);
    if (is_array($decoded)) {
        $oidcProviders = $decoded;
    }
}

return [
    // Empty = the address the request came in on (works behind HTTPS without any setting).
    'public_base_url' => rtrim((string) env('VARAGH_PUBLIC_BASE_URL', ''), '/'),

    // Create/update the tables on the first request after an upload (see App\Support\AutoMigrate).
    'auto_migrate' => (bool) env('VARAGH_AUTO_MIGRATE', true),

    // Run due scheduled work after ordinary requests when the host has no cron (see RunScheduleWithoutCron).
    'internal_cron' => (bool) env('VARAGH_INTERNAL_CRON', true),

    'jwt' => [
        // HMAC-SHA256 key, at least 32 bytes. Empty = derived from APP_KEY (development/test only).
        'secret' => (string) env('VARAGH_JWT_SECRET', ''),
        'issuer' => 'varagh-server',
        'access_ttl_seconds' => 15 * 60,
        'refresh_ttl_seconds' => 30 * 24 * 3600,
    ],

    'security' => [
        'bcrypt_rounds' => (int) env('BCRYPT_ROUNDS', 12),
        'cors_allowed_origins' => array_values(array_filter(array_map('trim', explode(',', (string) env('VARAGH_CORS_ORIGINS', ''))))),
        'rate_limit' => [
            'enabled' => (bool) env('VARAGH_RATE_LIMIT', true),
            'auth_per_minute' => 20,       // login/register/refresh/sms attempts per client IP
            'purchase_per_minute' => 30,   // order/payment mutations per signed-in reader
            'callback_per_minute' => 60,   // public payment callbacks per client IP
            'analytics_per_minute' => 60,  // analytics batches per client IP
            'mcp_per_minute' => (int) env('VARAGH_RATE_MCP', 120),
        ],
    ],

    'storage' => [
        'root' => (string) (env('VARAGH_STORAGE_ROOT') ?: storage_path('app/varagh')),
        'max_pdf_bytes' => 512 * 1024 * 1024,
        'max_audio_bytes' => 1024 * 1024 * 1024,
        'max_cover_bytes' => 5 * 1024 * 1024,
        'max_avatar_bytes' => 2 * 1024 * 1024,
        // Books without a cover get a generated one (gradient with soft circles) when they are added or published.
        'auto_cover' => (bool) env('VARAGH_AUTO_COVER', true),
    ],

    'store' => [
        'default_currency' => (string) env('VARAGH_STORE_CURRENCY', 'IRR'),
        'order_ttl_minutes' => 30,
    ],

    'payment' => [
        // ZARINPAL or SANDBOX
        'default_provider' => (string) env('VARAGH_PAYMENT_PROVIDER', 'ZARINPAL'),
        'app_return_url' => 'varagh://payment/result',
        'zarinpal' => [
            'enabled' => (bool) env('VARAGH_ZARINPAL_ENABLED', false),
            'merchant_id' => (string) env('VARAGH_ZARINPAL_MERCHANT_ID', ''),
            'request_url' => 'https://payment.zarinpal.com/pg/v4/payment/request.json',
            'verify_url' => 'https://payment.zarinpal.com/pg/v4/payment/verify.json',
            'start_pay_url' => 'https://payment.zarinpal.com/pg/StartPay/',
            'currency' => (string) env('VARAGH_ZARINPAL_CURRENCY', 'IRR'),
            'timeout_seconds' => 10,
        ],
        // Local simulated gateway; refused in production.
        'sandbox' => [
            'enabled' => (bool) env('VARAGH_PAYMENT_SANDBOX_ENABLED', false),
            'webhook_secret' => (string) env('VARAGH_PAYMENT_SANDBOX_SECRET', ''),
        ],
    ],

    'auth' => [
        // v1 switch: false = readers can browse and download FREE books without an account.
        'login_required' => (bool) env('VARAGH_LOGIN_REQUIRED', false),
        'password_login_enabled' => (bool) env('VARAGH_LOGIN_PASSWORD', true),
        // Off unless the deployment has a real SMS gateway (Kavenegar) configured: a code printed to a log is no sign-in.
        'phone_login_enabled' => (bool) env('VARAGH_LOGIN_PHONE', false),
        'oidc_login_enabled' => (bool) env('VARAGH_LOGIN_OIDC', false),
        'sms' => [
            'provider' => (string) env('VARAGH_SMS_PROVIDER', 'LOG'), // LOG (development) or KAVENEGAR
            'pepper' => (string) env('VARAGH_SMS_PEPPER', ''),
            'code_length' => 6,
            'code_ttl_seconds' => 120,
            'max_attempts' => 5,
            'resend_cooldown_seconds' => 60,
            'daily_limit_per_phone' => 10,
            'kavenegar' => [
                'api_key' => (string) env('VARAGH_KAVENEGAR_API_KEY', ''),
                'template' => (string) env('VARAGH_KAVENEGAR_TEMPLATE', ''),
                'base_url' => 'https://api.kavenegar.com/v1/',
            ],
        ],
        // [{id, name, issuer, client_ids: [], app_client_id?, scopes?: []}]
        'oidc_providers' => $oidcProviders,
    ],

    'analytics' => [
        'enabled' => (bool) env('VARAGH_ANALYTICS_ENABLED', true),
        'retention_days' => (int) env('VARAGH_ANALYTICS_RETENTION_DAYS', 365),
        // The calendar in which "a day of reading" is counted.
        'timezone' => (string) env('VARAGH_ANALYTICS_TIMEZONE', 'Asia/Tehran'),
    ],

    'admin' => [
        'bootstrap_email' => (string) env('VARAGH_ADMIN_EMAIL', ''),
        'bootstrap_password' => (string) env('VARAGH_ADMIN_PASSWORD', ''),
        'bootstrap_username' => (string) env('VARAGH_ADMIN_USERNAME', 'admin'),
    ],
];
