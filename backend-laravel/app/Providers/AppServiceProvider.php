<?php

namespace App\Providers;

use App\Services\Identity\DiscoveringOidcTokenVerifier;
use App\Services\Identity\OidcTokenVerifier;
use App\Services\Security\JwtService;
use App\Services\Security\PasswordService;
use App\Services\Sms\KavenegarSmsSender;
use App\Services\Sms\LoggingSmsSender;
use App\Services\Sms\SmsSender;
use App\Services\Storage\StorageService;
use App\Support\AutoMigrate;
use App\Support\StartupGuard;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(StorageService::class);
        $this->app->singleton(JwtService::class);
        $this->app->singleton(PasswordService::class);
        $this->app->singleton(\App\Services\Commerce\DiscountService::class); // remembers the running discounts for one request
        $this->app->bind(OidcTokenVerifier::class, DiscoveringOidcTokenVerifier::class);
        $this->app->bind(SmsSender::class, fn () => strtoupper((string) config('varagh.auth.sms.provider')) === 'KAVENEGAR'
            ? new KavenegarSmsSender() : new LoggingSmsSender());
    }

    public function boot(): void
    {
        StartupGuard::switchOffIncompleteLogins($this->app->environment('production'));
        StartupGuard::check(config('varagh'), $this->app->environment('production'));

        // Tables appear by themselves on the first web request; tests and console commands manage their own schema.
        if (! $this->app->runningInConsole() && ! $this->app->environment('testing') && config('varagh.auto_migrate')) {
            AutoMigrate::run();
        }

        $enabled = fn () => (bool) config('varagh.security.rate_limit.enabled');
        $limit = fn (string $key, callable $by) => fn (Request $request) => $enabled()
            ? Limit::perMinute((int) config("varagh.security.rate_limit.{$key}"))->by($by($request))
            : Limit::none();

        // Credential and SMS endpoints: per client IP.
        RateLimiter::for('auth', $limit('auth_per_minute', fn (Request $r) => 'auth:'.$r->ip()));
        RateLimiter::for('callback', $limit('callback_per_minute', fn (Request $r) => 'cb:'.$r->ip()));
        RateLimiter::for('mcp', $limit('mcp_per_minute', fn (Request $r) => 'mcp:'.$r->ip()));
        RateLimiter::for('analytics', $limit('analytics_per_minute', fn (Request $r) => 'an:'.$r->ip()));
        // Purchases: per reader (hash of the bearer token), so one reader cannot lock others out behind a shared IP.
        RateLimiter::for('purchase', $limit('purchase_per_minute', fn (Request $r) => 'buy:'
            .($r->header('Authorization') ? hash('sha256', (string) $r->header('Authorization')) : $r->ip())));
    }
}
