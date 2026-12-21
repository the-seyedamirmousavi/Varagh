<?php

/*
 * Every tunable of the Varagh server. Secrets come from environment variables (.env.example lists them);
 * nothing here is a production-usable secret.
 */

// Google sign-in of Varagh's own app (client ids are public; the web client's secret is never needed). The Android
// app asks Google for an ID token with the web client as serverClientId, so tokens carry the web client as audience;
// the Android client only ties the package name and signing key (SHA-1) to the project.
$oidcProviders = [[
    'id' => 'google', 'name' => 'Google', 'issuer' => 'https://accounts.google.com',
    'client_ids' => [
        '401855947589-c0eorp3dsm0rjeusqabijv1h046h83me.apps.googleusercontent.com', // web
        '401855947589-a26bt417rl8strikd7prht0snrt9g9gk.apps.googleusercontent.com', // android (com.mid.varagh)
        '401855947589-7om6destk9uuhcbqsnkvqaou1bqjti99.apps.googleusercontent.com', // android, debug builds
    ],
    'app_client_id' => '401855947589-c0eorp3dsm0rjeusqabijv1h046h83me.apps.googleusercontent.com',
]];
// Other or different providers are declared as JSON (replacing the default) so a deployment needs no code change:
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

    // Banner posters: the visitor's country (from the IP) picks the language of the poster they see.
    'posters' => [
        'countries' => array_merge(
            ['IR' => 'fa', 'AF' => 'fa', 'TJ' => 'fa', 'RU' => 'ru', 'BY' => 'ru', 'KZ' => 'ru', 'KG' => 'ru'],
            // e.g. VARAGH_POSTER_COUNTRIES="DE:en,UZ:ru" adds or changes countries
            collect(explode(',', (string) env('VARAGH_POSTER_COUNTRIES', '')))->filter(fn ($p) => str_contains($p, ':'))
                ->mapWithKeys(fn ($p) => [strtoupper(trim(explode(':', $p)[0])) => strtolower(trim(explode(':', $p)[1]))])->all(),
        ),
        'default' => (string) env('VARAGH_POSTER_DEFAULT', 'en'),
        'fallback' => ['en', 'fa'],
        'max_bytes' => 8 * 1024 * 1024,
    ],

    // The public website (/, /books, /download): where readers get the app. The QR codes point here.
    'site' => [
        'download_url' => (string) env('VARAGH_DOWNLOAD_URL', 'https://varagh.m-id.ir/download/varagh.apk'),
        // Optional second store (e.g. Myket); empty hides its button.
        'second_store_url' => (string) env('VARAGH_SECOND_STORE_URL', ''),
        'second_store_name' => (string) env('VARAGH_SECOND_STORE_NAME', 'مایکت'),
    ],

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
            'premium_per_minute' => 10,    // premium purchases started per installation and per IP
        ],
        // The shield in front of everything (App\Http\Middleware\Shield): requests per client address, and a ban for
        // one that keeps going over. A reader in the app makes a few requests a minute; a page of the site, a dozen.
        'shield' => [
            'enabled' => (bool) env('VARAGH_SHIELD', true),
            'per_10_seconds' => (int) env('VARAGH_SHIELD_BURST', 60),
            'per_minute' => (int) env('VARAGH_SHIELD_PER_MINUTE', 240),
            'strikes_before_ban' => (int) env('VARAGH_SHIELD_STRIKES', 5),
            'strike_window_seconds' => 600,
            'ban_minutes' => (int) env('VARAGH_SHIELD_BAN_MINUTES', 30),
            // addresses (or ranges, 10.0.0.0/8) never limited: comma separated
            'allow' => array_values(array_filter(array_map('trim', explode(',', (string) env('VARAGH_SHIELD_ALLOW', ''))))),
        ],
        // Proxies whose X-Forwarded-For is believed: the host's own (private and loopback addresses) and, if the site
        // is behind a CDN such as ArvanCloud, its ranges (comma separated in VARAGH_TRUSTED_PROXIES). Believing everyone
        // would let any client claim any address and walk around every limit.
        'trusted_proxies' => array_values(array_filter(array_merge(
            ['127.0.0.1/8', '::1', '10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16', 'fc00::/7'],
            array_map('trim', explode(',', (string) env('VARAGH_TRUSTED_PROXIES', ''))),
        ))),
    ],

    // «صداها»: readers' recordings
    'voices' => [
        'max_chapters' => 200,
        'max_chapter_bytes' => (int) env('VARAGH_VOICE_MAX_CHAPTER_MB', 200) * 1024 * 1024,
        // open reports that hide a work or a comment until an admin decides
        'hide_after_reports' => (int) env('VARAGH_HIDE_AFTER_REPORTS', 3),
        // What a creator needs before a recording can be for gold members only (0 switches a condition off).
        // The panel's «مدل درآمد» page changes these (App\Services\Settings\RevenueSettings).
        'gold' => [
            'min_minutes' => 60,        // published audio, in all
            'min_listeners' => 20,      // different listeners in the last 30 days
            'min_rating' => 4.0,        // the average of their reviews ...
            'min_votes' => 10,          // ... over at least this many reviews
            'min_age_days' => 30,       // since their first published recording
            'no_copyright_reports' => true, // no open copyright report on any of their recordings
            'first_review' => true,     // the admin approves each creator's first gold recording
        ],
    ],

    // The month's split of gold memberships (App\Services\Accounting\AccountingService)
    'accounting' => [
        // of each paying member's money, what goes to the creators of the gold recordings they listened to
        'creator_share_percent' => (int) env('VARAGH_CREATOR_SHARE', 40),
        // a member who used the app less than this in the month: the creators' part of their money goes to the common
        // fund, shared by all creators by their gold minutes (against a few fake members feeding one creator)
        'low_usage_minutes' => 30,
        // no creator gets more than this part of one member's creators' share; the rest goes to the common fund
        'max_creator_share_percent' => 60,
        // the first months creators are paid: the creators' fund is at least this much, Varagh adds what is missing
        'support_months' => 6,
        'support_min_fund' => 20_000_000,       // rials (2,000,000 toman)
        'support_max_per_creator' => 5_000_000, // rials (500,000 toman) of what Varagh adds, per creator
        'support_start_month' => '',            // Y-m; empty: the first month that paid creators
        // a month is closed (and creators can withdraw) on this day of the next month
        'settle_day' => 5,
        // the smallest withdrawal a creator can ask for (rials; 1,000,000 = 100,000 toman); less waits for next month
        'min_payout' => (int) env('VARAGH_MIN_PAYOUT', 1_000_000),
    ],

    // «دوستانت را بیاور» (App\Services\Referral\ReferralService)
    'referral' => [
        'every' => 1,               // friends who count ...
        'reward_days' => 7,         // ... give the inviter this many days of gold
        'invitee_days' => 7,        // the invited friend's welcome gold, when they enter the code
        'min_minutes' => 10,        // a friend counts after reading or listening this long ...
        'min_days' => 2,            // ... on at least this many different days
        'max_reward_days' => 60,    // the most gold an inviter can earn from invitations, ever (0: no limit)
        'redeem_within_days' => 7,  // a code is entered within this many days of making the account
        // once Varagh has this many paying members (0: never), a friend counts only when they buy a membership,
        // and gives the inviter this many days
        'paid_after_members' => 100,
        'paid_reward_days' => 30,
    ],

    // Readers in Iran: Persian, toman. Everyone else: English, US dollars (App\Support\Region).
    'region' => [
        'toman_countries' => ['IR'],
        'persian_countries' => ['IR', 'AF', 'TJ'],
        // rials per US dollar, for books without a dollar price of their own
        'irr_per_usd' => (int) env('VARAGH_IRR_PER_USD', 1_000_000),
    ],

    'premium' => [
        // Buying a plan (bank card / crypto). Off until a gateway is ready; granting from the panel always works.
        'purchase_enabled' => (bool) env('VARAGH_PREMIUM_PURCHASE', false),
        // The bank gateway (CARD) among the ways of paying; the panel's «ورود و پرداخت» page decides it from then on.
        'card_enabled' => (bool) env('VARAGH_PAY_CARD', true),
        // Paying in dollars / crypto is hidden from readers (they are in Iran) until this is switched on.
        'crypto_visible' => (bool) env('VARAGH_CRYPTO_VISIBLE', false),
        // the plan the purchase page opens on (its length in days)
        'default_plan_days' => 365,
        // a member who renews before their membership runs out (or within this many days after) keeps the price
        // they paid, while the plans' prices go up
        'price_lock' => true,
        'price_lock_grace_days' => 0,
        // the app reminds the member to renew this many days before the end
        'reminder_days' => [3, 1],
        // the prices by stage of the library, in toman; the panel's «مدل درآمد» page writes the chosen stage into the plans
        'price_stages' => [
            'FOUNDER' => ['name' => 'شروع (بنیان‌گذار)', 'prices' => [30 => 99_000, 90 => 249_000, 365 => 690_000]],
            'GROWTH' => ['name' => 'کتابخانهٔ متوسط', 'prices' => [30 => 149_000, 90 => 399_000, 365 => 990_000]],
            'FULL' => ['name' => 'کتابخانهٔ کامل', 'prices' => [30 => 249_000, 90 => 699_000, 365 => 1_290_000]],
        ],
        'price_stage' => '',
        // The welcome gift: the first N installations (counted from the first new one after setup) get D days of gold.
        // Made once as a campaign in the database; the panel manages it from then on.
        'welcome_gift' => [
            'enabled' => (bool) env('VARAGH_WELCOME_GIFT', true),
            'name' => 'هدیهٔ ۱۰۰ نصب اول',
            'installs' => (int) env('VARAGH_WELCOME_GIFT_INSTALLS', 100),
            'days' => (int) env('VARAGH_WELCOME_GIFT_DAYS', 180),
        ],
    ],

    'mcp' => [
        // Web pages allowed to call /v1/mcp (Claude Code sends no Origin). "*.example.com" covers subdomains;
        // VARAGH_MCP_ORIGINS="my.site,*.other.site" adds more, "*" allows any.
        'origins' => array_values(array_filter(array_merge(
            ['claude.ai', '*.claude.ai', 'claude.com', '*.claude.com', '*.anthropic.com', 'localhost', '127.0.0.1'],
            array_map('trim', explode(',', (string) env('VARAGH_MCP_ORIGINS', ''))),
        ))),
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
            // On by itself once the merchant id is filled in; VARAGH_ZARINPAL_ENABLED=false switches it off anyway.
            'enabled' => (bool) env('VARAGH_ZARINPAL_ENABLED', (string) env('VARAGH_ZARINPAL_MERCHANT_ID', '') !== ''),
            'merchant_id' => (string) env('VARAGH_ZARINPAL_MERCHANT_ID', ''),
            'request_url' => 'https://payment.zarinpal.com/pg/v4/payment/request.json',
            'verify_url' => 'https://payment.zarinpal.com/pg/v4/payment/verify.json',
            'start_pay_url' => 'https://payment.zarinpal.com/pg/StartPay/',
            'currency' => (string) env('VARAGH_ZARINPAL_CURRENCY', 'IRR'),
            'timeout_seconds' => 10,
        ],
        // The crypto gateway premium plans can be paid with (priced in USD). Only the simulated one exists so far;
        // a real one is added as a PaymentProvider class (see CryptoSandboxPaymentProvider) and named here.
        'crypto_provider' => (string) env('VARAGH_CRYPTO_PROVIDER', 'CRYPTO_SANDBOX'),
        'crypto_sandbox' => [
            'enabled' => (bool) env('VARAGH_CRYPTO_SANDBOX_ENABLED', false),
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
        'oidc_login_enabled' => (bool) env('VARAGH_LOGIN_OIDC', true),
        // Development only: the login screen lists sample accounts and signs in with one tap (refused in production).
        'demo_login' => (bool) env('VARAGH_DEMO_LOGIN', false),
        'sms' => [
            'provider' => (string) env('VARAGH_SMS_PROVIDER', 'LOG'), // LOG (development), SMSIR or KAVENEGAR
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
            // sms.ir verify: the numeric id of the approved template whose text carries #CODE#
            'smsir' => [
                'api_key' => (string) env('VARAGH_SMSIR_API_KEY', ''),
                'template_id' => (string) env('VARAGH_SMSIR_TEMPLATE_ID', ''),
                'code_parameter' => 'CODE',
                'base_url' => 'https://api.sms.ir/v1/',
            ],
        ],
        // [{id, name, issuer, client_ids: [], app_client_id?, scopes?: []}]
        'oidc_providers' => $oidcProviders,
    ],

    // Finding out why something fails on the host (the panel's «لاگ درخواست‌ها»).
    'diagnostics' => [
        // all: every API request; errors: only answers of 400 and above; off
        'api_log' => (string) env('VARAGH_API_LOG', 'all'),
        'api_log_days' => (int) env('VARAGH_API_LOG_DAYS', 14),
    ],

    'analytics' => [
        'enabled' => (bool) env('VARAGH_ANALYTICS_ENABLED', true),
        'retention_days' => (int) env('VARAGH_ANALYTICS_RETENTION_DAYS', 365),
        // The calendar in which "a day of reading" is counted.
        'timezone' => (string) env('VARAGH_ANALYTICS_TIMEZONE', 'Asia/Tehran'),
        // The app (1.3 and later) checks in once a day in the background; this many silent days count as "removed".
        'uninstall_after_days' => (int) env('VARAGH_UNINSTALL_AFTER_DAYS', 4),
    ],

    'admin' => [
        'bootstrap_email' => (string) env('VARAGH_ADMIN_EMAIL', ''),
        'bootstrap_password' => (string) env('VARAGH_ADMIN_PASSWORD', ''),
        'bootstrap_username' => (string) env('VARAGH_ADMIN_USERNAME', 'admin'),
    ],
];
