<?php

use App\Http\Controllers\Panel\DeveloperPanelController;
use App\Http\Controllers\Panel\SecurityPanelController;
use App\Http\Controllers\Panel\PanelController;
use App\Http\Controllers\Panel\PremiumPanelController;
use App\Http\Controllers\Panel\VoicePanelController;
use App\Http\Controllers\SiteController;
use Illuminate\Support\Facades\Route;

/*
 * The admin panel: server-rendered pages for everything the admin API can do (books, files, audio, who may read them,
 * categories, orders and refunds, readers, analytics, automatic import). It uses the same services as the API.
 */
// The public website: a tour of Varagh and its books that ends at the download page.
Route::post('/site-events', \App\Http\Controllers\SiteMetricsController::class)->middleware('throttle:120,1')->block(5,3);
Route::name('site.')->group(function () {
    Route::get('/sitemap-{part}.xml',[SiteController::class,'sitemap'])->whereNumber('part')->name('sitemap.part');
    Route::get('/', [SiteController::class, 'home'])->name('home');
    Route::get('/books', [SiteController::class, 'books'])->name('books');
    Route::get('/books/{id}', [SiteController::class, 'book'])->name('book');
    Route::get('/download', [SiteController::class, 'downloadPage'])->name('download');
    Route::get('/i/{code}', [SiteController::class, 'invite'])->name('invite');
    Route::get('/sitemap.xml', [SiteController::class, 'sitemap'])->name('sitemap');
});

// The creators' web dashboard: signed in from the app with a one-time link.
Route::prefix('dashboard')->name('dashboard.')->group(function () {
    $c = \App\Http\Controllers\Dashboard\DashboardController::class;
    Route::get('/login', [$c, 'loginPage'])->name('login');
    Route::get('/login/{token}', [$c, 'login'])->middleware('throttle:auth')->name('login.token');
    Route::post('/google', [$c, 'google'])->middleware('throttle:auth')->name('google');
    Route::middleware('creator')->group(function () use ($c) {
        Route::post('/logout', [$c, 'logout'])->name('logout');
        Route::get('/', [$c, 'home'])->name('home');
        Route::get('/works', [$c, 'works'])->name('works');
        Route::get('/books', [$c, 'books'])->name('books');
        Route::post('/books/{id}', [$c, 'updateBook'])->whereUuid('id')->name('books.update');
        Route::get('/payouts', [$c, 'payouts'])->name('payouts');
        Route::get('/payouts/{id}/receipt', [$c, 'payoutReceipt'])->whereUuid('id')->name('payouts.receipt');
        Route::post('/payouts', [$c, 'requestPayout'])->name('payouts.request');
        Route::post('/payouts/{id}/cancel', [$c, 'cancelPayout'])->name('payouts.cancel');
        Route::get('/profile', [$c, 'profile'])->name('profile');
        Route::post('/profile', [$c, 'saveProfile'])->name('profile.save');
    });
});

Route::prefix('admin')->name('panel.')->group(function () {
    Route::get('/login', [PanelController::class, 'loginForm'])->name('login');
    Route::post('/login', [PanelController::class, 'login'])->middleware('throttle:auth')->name('login.submit');
    Route::post('/setup', [PanelController::class, 'setup'])->middleware('throttle:auth')->name('setup');

    Route::middleware(['panel', 'chunked'])->group(function () {
        Route::get('/sep-test', [\App\Http\Controllers\SepTestCheckoutController::class, 'page'])->name('sep-test');
        Route::post('/sep-test/start', [\App\Http\Controllers\SepTestCheckoutController::class, 'start'])->middleware('throttle:2,1')->name('sep-test.start');
        Route::get('/sep-test/logs', [\App\Http\Controllers\SepTestCheckoutController::class, 'logs'])->name('sep-test.logs');
        Route::get('/gutenberg', [\App\Http\Controllers\Panel\GutenbergController::class, 'show'])->name('gutenberg');
        Route::post('/gutenberg', [\App\Http\Controllers\Panel\GutenbergController::class, 'store'])->middleware('throttle:2,1');
        Route::post('/gutenberg/step', [\App\Http\Controllers\Panel\GutenbergController::class, 'step'])->middleware('throttle:120,1')->name('gutenberg.step');
        Route::post('/logout', [PanelController::class, 'logout'])->name('logout');
        Route::post('/uploads/chunk', [PanelController::class, 'uploadChunk'])->name('uploads.chunk');
        Route::post('/demo/install', [PanelController::class, 'installDemo'])->name('demo.install');
        Route::post('/demo/remove', [PanelController::class, 'removeDemo'])->name('demo.remove');
        Route::get('/', [PanelController::class, 'dashboard'])->name('dashboard');
        Route::post('/reading-chart-note', [PanelController::class, 'saveReadingChartNote'])->name('readingChartNote');

        Route::get('/books', [PanelController::class, 'books'])->name('books');
        Route::post('/books/access', [PanelController::class, 'access'])->name('books.access');
        Route::get('/books/create', [PanelController::class, 'createBook'])->name('books.create');
        Route::post('/books', [PanelController::class, 'storeBook'])->name('books.store');
        Route::get('/books/{id}/edit', [PanelController::class, 'editBook'])->name('books.edit');
        Route::post('/books/{id}', [PanelController::class, 'updateBook'])->name('books.update');
        Route::post('/books/{id}/status/{action}', [PanelController::class, 'bookStatus'])->name('books.status');
        Route::post('/books/{id}/delete', [PanelController::class, 'deleteBook'])->name('books.delete');
        Route::post('/books/{id}/move/{direction}', [PanelController::class, 'moveBook'])->name('books.move');
        Route::post('/books/{id}/pdf', [PanelController::class, 'uploadPdf'])->name('books.pdf');
        Route::post('/books/{id}/pdf/remove', [PanelController::class, 'removePdf'])->name('books.pdf.remove');
        Route::post('/books/{id}/editions', [PanelController::class, 'uploadEdition'])->name('books.editions');
        Route::post('/books/{id}/posters', [PanelController::class, 'uploadPoster'])->name('books.posters');
        Route::post('/books/{id}/posters/{language}/remove', [PanelController::class, 'removePoster'])->name('books.posters.remove');
        Route::get('/books/{id}/posters/{language}', [PanelController::class, 'poster'])->name('books.posters.show');
        Route::post('/books/{id}/editions/{language}/remove', [PanelController::class, 'removeEdition'])->name('books.editions.remove');
        Route::post('/books/{id}/cover', [PanelController::class, 'uploadCover'])->name('books.cover');
        Route::post('/books/{id}/cover/generate', [PanelController::class, 'generateCover'])->name('books.cover.generate');
        Route::get('/books/{id}/cover', [PanelController::class, 'cover'])->name('books.cover.show');
        Route::post('/books/{id}/tracks', [PanelController::class, 'addTrack'])->name('books.tracks.add');
        Route::post('/books/{id}/tracks/order', [PanelController::class, 'reorderTracks'])->name('books.tracks.order');
        Route::post('/books/{id}/tracks/{trackId}', [PanelController::class, 'updateTrack'])->name('books.tracks.update');
        Route::post('/books/{id}/tracks/{trackId}/delete', [PanelController::class, 'deleteTrack'])->name('books.tracks.delete');

        Route::get('/import', [PanelController::class, 'importForm'])->name('import');
        Route::post('/import', [PanelController::class, 'import'])->name('import.run');

        Route::get('/categories', [PanelController::class, 'categories'])->name('categories');
        Route::post('/categories', [PanelController::class, 'saveCategory'])->name('categories.save');
        Route::post('/categories/{id}/delete', [PanelController::class, 'deleteCategory'])->name('categories.delete');

        Route::get('/premium-orders', [PanelController::class, 'premiumOrders'])->name('premium-orders');
        Route::get('/orders', [PanelController::class, 'orders'])->name('orders');
        Route::post('/orders/{id}/refund', [PanelController::class, 'refund'])->name('orders.refund');
        Route::post('/entitlements', [PanelController::class, 'grant'])->name('entitlements.grant');
        Route::post('/entitlements/{userId}/{bookId}/revoke', [PanelController::class, 'revoke'])->name('entitlements.revoke');

        Route::get('/users', [PanelController::class, 'users'])->name('users');
        Route::post('/users/ai', [PanelController::class, 'createAiProfile'])->name('users.ai');
        Route::get('/users/{id}', [PanelController::class, 'showUser'])->name('users.show');
        Route::post('/users/{id}', [PanelController::class, 'updateUser'])->name('users.update');
        Route::post('/users/{id}/block', [PanelController::class, 'blockAccess'])->name('users.block');
        Route::post('/users/{id}/revoke', [PanelController::class, 'revokeAccess'])->name('users.revoke');
        Route::post('/users/{id}/unblock', [PanelController::class, 'unblockAccess'])->name('users.unblock');
        Route::post('/users/{id}/grant', [PanelController::class, 'grantAccess'])->name('users.grant');


        Route::get('/voices', [VoicePanelController::class, 'index'])->name('voices');
        Route::post('/voices/decide', [VoicePanelController::class, 'decide'])->name('voices.decide');
        Route::post('/voices/{id}/gold', [VoicePanelController::class, 'gold'])->name('voices.gold');
        Route::get('/accounting', [\App\Http\Controllers\Panel\AccountingPanelController::class, 'index'])->name('accounting');
        Route::post('/accounting/close', [\App\Http\Controllers\Panel\AccountingPanelController::class, 'close'])->name('accounting.close');
        Route::post('/accounting/payout', [\App\Http\Controllers\Panel\AccountingPanelController::class, 'payout'])->name('accounting.payout');
        Route::post('/accounting/requests/{id}/paid', [\App\Http\Controllers\Panel\AccountingPanelController::class, 'requestPaid'])->name('accounting.requests.paid');
        Route::post('/accounting/requests/{id}/reject', [\App\Http\Controllers\Panel\AccountingPanelController::class, 'requestReject'])->name('accounting.requests.reject');
        Route::get('/premium', [PremiumPanelController::class, 'index'])->name('premium');
        Route::post('/premium/grant', [PremiumPanelController::class, 'grant'])->name('premium.grant');
        Route::post('/premium/subscriptions/{id}/revoke', [PremiumPanelController::class, 'revoke'])->name('premium.revoke');
        Route::post('/premium/gifts', [PremiumPanelController::class, 'createGift'])->name('premium.gifts');
        Route::post('/premium/gifts/{id}/toggle', [PremiumPanelController::class, 'toggleGift'])->name('premium.gifts.toggle');
        Route::post('/premium/plans', [PremiumPanelController::class, 'createPlan'])->name('premium.plans');
        Route::post('/premium/plans/{id}/toggle', [PremiumPanelController::class, 'togglePlan'])->name('premium.plans.toggle');
        Route::get('/app-settings', [\App\Http\Controllers\Panel\AppSettingsPanelController::class, 'index'])->name('app-settings');
        Route::post('/app-settings', [\App\Http\Controllers\Panel\AppSettingsPanelController::class, 'save'])->name('app-settings.save');
        Route::get('/security', [SecurityPanelController::class, 'index'])->name('security');
        Route::get('/logs', [\App\Http\Controllers\Panel\ApiLogPanelController::class, 'index'])->name('logs');
        Route::get('/reviews', [\App\Http\Controllers\Panel\ReviewPanelController::class, 'index'])->name('reviews');
        Route::post('/reviews/{id}', [\App\Http\Controllers\Panel\ReviewPanelController::class, 'decide'])->name('reviews.decide');
        Route::get('/feedback', [\App\Http\Controllers\Panel\FeedbackPanelController::class, 'index'])->name('feedback');
        Route::post('/feedback/settings', [\App\Http\Controllers\Panel\FeedbackPanelController::class, 'settings'])->name('feedback.settings');
        Route::post('/feedback/read', [\App\Http\Controllers\Panel\FeedbackPanelController::class, 'read'])->name('feedback.read');
        Route::get('/push', [\App\Http\Controllers\Panel\PushPanelController::class, 'index'])->name('push');
        Route::post('/push', [\App\Http\Controllers\Panel\PushPanelController::class, 'send'])->name('push.send');
        Route::get('/revenue', [\App\Http\Controllers\Panel\RevenuePanelController::class, 'index'])->name('revenue');
        Route::post('/revenue', [\App\Http\Controllers\Panel\RevenuePanelController::class, 'save'])->name('revenue.save');
        Route::post('/revenue/prices', [\App\Http\Controllers\Panel\RevenuePanelController::class, 'prices'])->name('revenue.prices');
        Route::get('/roadmap', [\App\Http\Controllers\Panel\RoadmapPanelController::class, 'index'])->name('roadmap');
        Route::post('/roadmap/manual', [\App\Http\Controllers\Panel\RoadmapPanelController::class, 'manual'])->name('roadmap.manual');
        Route::post('/roadmap/phase', [\App\Http\Controllers\Panel\RoadmapPanelController::class, 'phase'])->name('roadmap.phase');
        Route::post('/roadmap/refresh', [\App\Http\Controllers\Panel\RoadmapPanelController::class, 'refresh'])->name('roadmap.refresh');
        Route::post('/security/ban', [SecurityPanelController::class, 'ban'])->name('security.ban');
        Route::post('/security/unban', [SecurityPanelController::class, 'unban'])->name('security.unban');
        Route::get('/developer', [DeveloperPanelController::class, 'index'])->name('developer');
        Route::get('/studio-tasks', [\App\Http\Controllers\Panel\StudioCommandController::class, 'index'])->name('studio.tasks');
    Route::get('/studio-computers', [DeveloperPanelController::class, 'studioComputers'])->name('studio.computers');
        Route::post('/studio-computers/{id}/access', [DeveloperPanelController::class, 'updateStudioComputer'])->name('studio.computers.access');
        Route::post('/developer/tokens', [DeveloperPanelController::class, 'create'])->name('developer.tokens.create');
        Route::post('/developer/tokens/{id}/revoke', [DeveloperPanelController::class, 'revoke'])->name('developer.tokens.revoke');
        Route::post('/developer/studio-tokens/{id}/revoke', [DeveloperPanelController::class, 'revokeStudio'])->name('developer.studio.revoke');
        Route::post('/developer/google-check', [DeveloperPanelController::class, 'googleCheck'])->name('developer.google');

        Route::get('/analytics', [PanelController::class, 'analytics'])->name('analytics');
        Route::post('/analytics/campaigns', [PanelController::class, 'addCampaign'])->name('analytics.campaigns.add');
        Route::get('/analytics/screens', [PanelController::class, 'analyticsScreens'])->name('analytics.screens');
        Route::get('/analytics/churn', [\App\Http\Controllers\Panel\ChurnPanelController::class, 'index'])->name('analytics.churn');
        Route::get('/analytics/installs', [PanelController::class, 'analyticsInstalls'])->name('analytics.installs');
        Route::get('/analytics/installs/{installId}', [PanelController::class, 'analyticsInstall'])->name('analytics.install');
        Route::get('/analytics/events', [PanelController::class, 'analyticsEvents'])->name('analytics.events');
        Route::get('/analytics/reading', [PanelController::class, 'analyticsReading'])->name('analytics.reading');
        Route::get('/analytics/reading/export', [PanelController::class, 'analyticsReadingExport'])->name('analytics.reading.export');
        Route::get('/analytics/export', [PanelController::class, 'analyticsExport'])->name('analytics.export');
    });
});

Route::prefix('v2')->middleware(['api', 'jwt:lenient'])->group(function () {
    foreach (['' => 'list', '/featured' => 'featured', '/recent' => 'recent', '/banners' => 'banners', '/search' => 'search'] as $suffix => $action) {
        Route::get('/books'.$suffix, [\App\Http\Controllers\CatalogController::class, $action]);
    }
});
Route::get('/v2/books/{id}', [\App\Http\Controllers\CatalogController::class, 'detail'])
    ->middleware(['api', 'jwt:optional']);






