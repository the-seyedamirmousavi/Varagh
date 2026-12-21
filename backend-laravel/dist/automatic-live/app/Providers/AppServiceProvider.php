<?php

namespace App\Providers;

use App\Services\Identity\DiscoveringOidcTokenVerifier;
use App\Services\Identity\OidcTokenVerifier;
use App\Services\Security\JwtService;
use App\Services\Security\PasswordService;
use App\Services\Sms\KavenegarSmsSender;
use App\Services\Sms\LoggingSmsSender;
use App\Services\Sms\SmsIrSmsSender;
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
        $this->app->bind(\App\Services\Catalog\CatalogService::class, \App\Services\Catalog\LocalizedSearchCatalog::class);
        $this->app->bind(\App\Services\Catalog\BookPresenter::class, \App\Services\Catalog\LocalizedBookPresenter::class);
        $this->app->singleton(StorageService::class);
        // One instance per request, so terminate() deletes the pieces this request joined.
        $this->app->singleton(\App\Http\Middleware\AssembleChunkedUploads::class);
        $this->app->singleton(JwtService::class);
        $this->app->singleton(PasswordService::class);
        $this->app->singleton(\App\Services\Commerce\DiscountService::class); // remembers the running discounts for one request
        $this->app->bind(OidcTokenVerifier::class, DiscoveringOidcTokenVerifier::class);
        $this->app->bind(SmsSender::class, fn () => match (strtoupper((string) config('varagh.auth.sms.provider'))) {
            'SMSIR' => new SmsIrSmsSender(),
            'KAVENEGAR' => new KavenegarSmsSender(),
            default => new LoggingSmsSender(),
        });
    }

    public function boot(): void
    {
        \Illuminate\Support\Facades\Route::middleware(['api','developer','admin','throttle:publish'])
            ->prefix('v1/publish/books/{id}/instagram')->group(function () {
                $posts = \App\Http\Controllers\InstagramPostController::class;
                \Illuminate\Support\Facades\Route::get('/', [$posts,'show'])->whereUuid('id');
                \Illuminate\Support\Facades\Route::post('/', [$posts,'store'])->whereUuid('id');
                \Illuminate\Support\Facades\Route::get('/{hash}', [$posts,'image'])->whereUuid('id')->where('hash','[a-f0-9]{64}');
            });
        $android = \App\Http\Controllers\AndroidReleaseController::class;
        \Illuminate\Support\Facades\Route::get('/download/varagh.apk', [$android, 'download']);
        \Illuminate\Support\Facades\Route::get('/download/varagh.json', [$android, 'info']);
        \Illuminate\Support\Facades\Route::post('/v1/publish/android-release', [$android, 'publish'])
            ->middleware(['api', 'developer', 'admin', 'throttle:publish']);

        // Older deployed Blade views still have store-specific button labels.
        if (is_file(storage_path('app/android-releases/current.json'))) {
            config(['varagh.site.download_url' => 'https://varagh.m-id.ir/download/varagh.apk']);
            $this->app['router']->pushMiddlewareToGroup('web', \App\Http\Middleware\DirectDownloadLabels::class);
        }

        \Illuminate\Support\Facades\Route::middleware(['web','panel','chunked'])->prefix('admin/sep-test')->group(function () {
            \Illuminate\Support\Facades\Route::get('/', [\App\Http\Controllers\SepTestCheckoutController::class,'page']);
            \Illuminate\Support\Facades\Route::post('/start', [\App\Http\Controllers\SepTestCheckoutController::class,'start'])->middleware('throttle:2,1');
            \Illuminate\Support\Facades\Route::get('/logs', [\App\Http\Controllers\SepTestCheckoutController::class,'logs']);
        });
        \Illuminate\Support\Facades\Route::middleware(['api','throttle:callback'])->post(
            '/v1/test/sep/return', [\App\Http\Controllers\SepTestCheckoutController::class,'returned']);
        \Illuminate\Support\Facades\Route::middleware(['api','developer','admin','throttle:publish'])
            ->prefix('v1/publish')->group(function () {
                \Illuminate\Support\Facades\Route::get('/studio-automatic/status',[\App\Http\Controllers\AutomaticTaskController::class,'status']);
                \Illuminate\Support\Facades\Route::post('/studio-automatic/claim',\App\Http\Controllers\AutomaticTaskController::class);
                \Illuminate\Support\Facades\Route::post('/studio-automatic/books/{id}/studio-work',\App\Http\Controllers\AutomaticBookWorkController::class)->whereUuid('id');
                \Illuminate\Support\Facades\Route::post('/studio-text-results',\App\Http\Controllers\AutomaticTextBatchController::class);
            });
        // The creators' dashboard: Persian digits, and rials shown as toman.
        \Illuminate\Support\Facades\View::composer('dashboard.*', fn ($view) => $view->with([
            'fa' => fn ($n, bool $group = true) => \App\Support\Fa::num($n, $group),
            'toman' => fn ($rials) => \App\Support\Fa::num(intdiv((int) $rials, 10)),
        ]));
        // The admin's choices in the panel (sign-in methods, ways of paying) over the .env, before the checks below.
        \App\Services\Settings\AppSettings::apply();
        // ... and the money side («مدل درآمد»: prices, the split, invitations, gold content)
        \App\Services\Settings\RevenueSettings::apply();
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
        // Starting purchases: per installation and per IP.
        RateLimiter::for('premium', fn (Request $r) => $enabled()
            ? [Limit::perMinute((int) config('varagh.security.rate_limit.premium_per_minute'))->by('pr:'.$r->ip()),
                Limit::perMinute((int) config('varagh.security.rate_limit.premium_per_minute'))->by('pri:'.$r->header('X-Install-Id'))]
            : Limit::none());
        RateLimiter::for('mcp', $limit('mcp_per_minute', fn (Request $r) => 'mcp:'.$r->ip()));
        // publishing books with a token: a few requests per book, never a flood
        RateLimiter::for('publish', fn (Request $r) => \Illuminate\Cache\RateLimiting\Limit::perMinute(120)->by('publish:'.$r->ip()));
        RateLimiter::for('studio-work', fn (Request $r) => Limit::perMinute(120)->by('studio-work:'.$r->ip()));
        RateLimiter::for('analytics', $limit('analytics_per_minute', fn (Request $r) => 'an:'.$r->ip()));
        // Purchases: per reader (hash of the bearer token), so one reader cannot lock others out behind a shared IP.
        RateLimiter::for('purchase', $limit('purchase_per_minute', fn (Request $r) => 'buy:'
            .($r->header('Authorization') ? hash('sha256', (string) $r->header('Authorization')) : $r->ip())));
    }
}



