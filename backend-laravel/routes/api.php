<?php

use App\Http\Controllers\ActivityController;
use App\Http\Controllers\AdminController;
use App\Http\Controllers\AnalyticsController;
use App\Http\Controllers\AppConfigController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\CatalogController;
use App\Http\Controllers\LibraryAccessController;
use App\Http\Controllers\MeController;
use App\Http\Controllers\MediaController;
use App\Http\Controllers\OrderController;
use App\Http\Controllers\PaymentCallbackController;
use App\Http\Controllers\SandboxGatewayController;
use Illuminate\Support\Facades\Route;

/*
 * All routes live under /v1 (see bootstrap/app.php). Middleware: "jwt" requires a bearer token,
 * "jwt:optional" lets anonymous callers through, "admin" additionally requires the ADMIN role.
 */

// ---------------------------------------------------------------- public: configuration and sign-in
Route::get('/config', [AppConfigController::class, 'config']);

// The MCP server for the developer's tools (Claude Code): a developer token from the admin panel is required.
Route::post('/mcp', [\App\Http\Controllers\McpController::class, 'handle'])->middleware(['developer', 'throttle:mcp']);
Route::match(['get', 'delete'], '/mcp', [\App\Http\Controllers\McpController::class, 'stream']);

Route::middleware('throttle:auth')->prefix('auth')->group(function () {
    Route::post('/register', [AuthController::class, 'register']);
    Route::post('/login', [AuthController::class, 'login']);
    Route::post('/phone/request', [AuthController::class, 'phoneRequest']);
    Route::post('/phone/verify', [AuthController::class, 'phoneVerify']);
    Route::post('/oidc', [AuthController::class, 'oidc']);
    Route::post('/refresh', [AuthController::class, 'refresh']);
    Route::post('/logout', [AuthController::class, 'logout']);
});
Route::post('/auth/logout-all', [AuthController::class, 'logoutAll'])->middleware('jwt');

// ---------------------------------------------------------------- public: catalog, covers, analytics
Route::middleware('jwt:optional')->group(function () {
    Route::get('/books', [CatalogController::class, 'list']);
    Route::get('/books/featured', [CatalogController::class, 'featured']);
    Route::get('/books/recent', [CatalogController::class, 'recent']);
    Route::get('/books/search', [CatalogController::class, 'search']);
    Route::get('/books/authors', [CatalogController::class, 'authors']);
    Route::get('/books/{id}', [CatalogController::class, 'detail']);
    Route::get('/categories', [CatalogController::class, 'categories']);

    // Free books can be read without an account (when login is optional); the services decide per book
    // and answer 401 for everything else.
    Route::get('/books/{id}/content', [MediaController::class, 'pdf']);
    Route::get('/books/{id}/audio', [MediaController::class, 'manifest']);
    Route::get('/books/{id}/audio/tracks/{trackId}/stream', [MediaController::class, 'stream']);
});
Route::get('/books/{id}/cover', [MediaController::class, 'cover']);
Route::get('/users/{id}/avatar', [MeController::class, 'publicAvatar']);

Route::middleware('throttle:analytics')->group(function () {
    Route::post('/analytics/events', [AnalyticsController::class, 'ingest'])->middleware('jwt:optional');
    Route::delete('/analytics/installs/{installId}', [AnalyticsController::class, 'erase']);
});

// ---------------------------------------------------------------- payment gateway callbacks (authenticated by verification)
Route::middleware('throttle:callback')->prefix('payments')->group(function () {
    Route::get('/callback/{provider}', [PaymentCallbackController::class, 'callback']);
    Route::post('/webhooks/{provider}', [PaymentCallbackController::class, 'webhook']);
});
Route::get('/payments/sandbox/pay/{reference}', [SandboxGatewayController::class, 'page']);
Route::post('/payments/sandbox/pay/{reference}/complete', [SandboxGatewayController::class, 'complete']);

// ---------------------------------------------------------------- signed-in readers
Route::middleware('jwt')->group(function () {
    Route::get('/me', [MeController::class, 'me']);
    Route::patch('/me', [MeController::class, 'patch']);
    Route::post('/me/avatar', [MeController::class, 'avatar']);

    Route::middleware('throttle:purchase')->group(function () {
        Route::post('/orders', [OrderController::class, 'create']);
        Route::post('/orders/{id}/payments', [OrderController::class, 'pay']);
        Route::post('/orders/{id}/cancel', [OrderController::class, 'cancel']);
    });
    Route::get('/orders/{id}', [OrderController::class, 'get']);
    Route::get('/me/orders', [OrderController::class, 'myOrders']);
    Route::get('/payments/providers', [OrderController::class, 'providers']);

    Route::get('/me/purchases', [LibraryAccessController::class, 'purchases']);
    Route::get('/books/{id}/access', [LibraryAccessController::class, 'access']);

    Route::get('/books/{id}/audio/progress', [MediaController::class, 'progress']);
    Route::put('/books/{id}/audio/progress', [MediaController::class, 'saveProgress']);
    Route::get('/me/listening', [MediaController::class, 'listening']);

    Route::get('/library', [ActivityController::class, 'library']);
    Route::post('/library', [ActivityController::class, 'add']);
    Route::patch('/library/{id}', [ActivityController::class, 'patch']);
    Route::delete('/library/{id}', [ActivityController::class, 'remove']);
    Route::post('/sessions', [ActivityController::class, 'sessions']);
    Route::get('/me/stats', [ActivityController::class, 'stats']);
    Route::get('/users/{username}', [ActivityController::class, 'reader']);
    Route::post('/users/{id}/follow', [ActivityController::class, 'follow']);
    Route::delete('/users/{id}/follow', [ActivityController::class, 'unfollow']);
    Route::get('/feed', [ActivityController::class, 'feed']);
    Route::get('/books/{id}/readers', [ActivityController::class, 'readers']);
});

// ---------------------------------------------------------------- administration
Route::middleware(['jwt', 'admin'])->prefix('admin')->group(function () {
    Route::get('/books', [AdminController::class, 'list']);
    Route::post('/books', [AdminController::class, 'create']);
    Route::get('/books/{id}', [AdminController::class, 'get']);
    Route::put('/books/{id}', [AdminController::class, 'update']);
    Route::delete('/books/{id}', [AdminController::class, 'delete']);
    Route::post('/books/{id}/publish', [AdminController::class, 'publish']);
    Route::post('/books/{id}/unpublish', [AdminController::class, 'unpublish']);
    Route::post('/books/{id}/archive', [AdminController::class, 'archive']);
    Route::put('/books/{id}/audiobook', [AdminController::class, 'audiobook']);
    Route::post('/books/import', [AdminController::class, 'importBooks']);
    Route::post('/books/import-folder', [AdminController::class, 'importFolder']);
    Route::post('/books/prices', [AdminController::class, 'prices']);
    Route::get('/users', [AdminController::class, 'users']);
    Route::patch('/users/{id}', [AdminController::class, 'updateUser']);

    Route::post('/books/{id}/content', [AdminController::class, 'uploadPdf']);
    Route::delete('/books/{id}/content', [AdminController::class, 'removePdf']);
    Route::post('/books/{id}/cover', [AdminController::class, 'uploadCover']);
    Route::post('/books/{id}/cover/generate', [AdminController::class, 'generateCover']);
    Route::get('/books/{id}/cover', [AdminController::class, 'coverPreview']);
    Route::post('/books/{id}/audio/tracks', [AdminController::class, 'addTrack']);
    Route::put('/books/{id}/audio/tracks/order', [AdminController::class, 'reorder']);
    Route::patch('/books/{id}/audio/tracks/{trackId}', [AdminController::class, 'updateTrack']);
    Route::delete('/books/{id}/audio/tracks/{trackId}', [AdminController::class, 'deleteTrack']);

    Route::post('/categories', [AdminController::class, 'createCategory']);
    Route::put('/categories/{id}', [AdminController::class, 'updateCategory']);
    Route::delete('/categories/{id}', [AdminController::class, 'deleteCategory']);

    Route::get('/orders', [AdminController::class, 'orders']);
    Route::post('/orders/{id}/refund', [AdminController::class, 'refund']);
    Route::post('/entitlements', [AdminController::class, 'grant']);
    Route::delete('/users/{userId}/entitlements/{bookId}', [AdminController::class, 'revoke']);
    Route::get('/users/{userId}/entitlements', [AdminController::class, 'userEntitlements']);
    Route::post('/users/{userId}/entitlements/{bookId}/block', [AdminController::class, 'blockAccess']);
    Route::delete('/users/{userId}/entitlements/{bookId}/block', [AdminController::class, 'unblockAccess']);
    Route::get('/books/{id}/access', [AdminController::class, 'bookAccess']);
    Route::get('/audit', [AdminController::class, 'audit']);

    Route::get('/analytics/summary', [AnalyticsController::class, 'summary']);
    Route::get('/analytics/installs', [AnalyticsController::class, 'installs']);
    Route::get('/analytics/installs/{installId}', [AnalyticsController::class, 'install']);
    Route::get('/analytics/flow', [AnalyticsController::class, 'flow']);
    Route::get('/analytics/reading', [AnalyticsController::class, 'reading']);
    Route::get('/analytics/reading.csv', [AnalyticsController::class, 'readingExport']);
    Route::get('/analytics/events', [AnalyticsController::class, 'events']);
    Route::get('/analytics/export.csv', [AnalyticsController::class, 'export']);
});
