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
Route::get('/region', [AppConfigController::class, 'region'])->middleware('jwt:optional');

// The MCP server for the developer's tools (Claude Code): a developer token from the admin panel is required.
Route::middleware('mcp.origin')->group(function () {
    Route::post('/mcp', [\App\Http\Controllers\McpController::class, 'handle'])->middleware(['developer', 'throttle:mcp']);
    Route::match(['get', 'delete'], '/mcp', [\App\Http\Controllers\McpController::class, 'stream']);
    Route::options('/mcp', fn () => response('', 204)); // CORS preflight, answered by mcp.origin
});

Route::middleware('throttle:auth')->prefix('auth')->group(function () {
    Route::post('/register', [AuthController::class, 'register']);
    Route::post('/login', [AuthController::class, 'login']);
    Route::post('/phone/request', [AuthController::class, 'phoneRequest']);
    Route::post('/phone/verify', [AuthController::class, 'phoneVerify']);
    Route::post('/oidc', [AuthController::class, 'oidc']);
    Route::post('/demo', [AuthController::class, 'demo']);
    Route::post('/refresh', [AuthController::class, 'refresh']);
    Route::post('/logout', [AuthController::class, 'logout']);
});
Route::post('/auth/logout-all', [AuthController::class, 'logoutAll'])->middleware('jwt');

// ---------------------------------------------------------------- public: catalog, covers, analytics
// The store's lists: shown to everyone, so an expired token must never leave the store empty (jwt:lenient).
Route::middleware('jwt:lenient')->group(function () {
    Route::get('/books', [CatalogController::class, 'list']);
    Route::get('/books/featured', [CatalogController::class, 'featured']);
    Route::get('/books/recent', [CatalogController::class, 'recent']);
    Route::get('/books/banners', [CatalogController::class, 'banners']);
    Route::get('/books/search', [CatalogController::class, 'search']);
    Route::get('/books/authors', [CatalogController::class, 'authors']);
    Route::get('/books/preparations', [CatalogController::class, 'preparations']);
    Route::get('/categories', [CatalogController::class, 'categories']);
});
Route::middleware('jwt:optional')->group(function () {
    Route::get('/books/{id}', [CatalogController::class, 'detail']);

    // Free books can be read without an account (when login is optional); the services decide per book
    // and answer 401 for everything else.
    Route::get('/books/{id}/content', [MediaController::class, 'pdf']);
    Route::get('/books/{id}/audio', [MediaController::class, 'manifest']);
    Route::get('/books/{id}/audio/tracks/{trackId}/stream', [MediaController::class, 'stream']);
});
Route::get('/books/{id}/cover', [MediaController::class, 'cover'])->middleware('jwt:lenient');
Route::get('/books/{id}/posters/{language}', [MediaController::class, 'poster'])->middleware('jwt:lenient');
Route::get('/users/{id}/avatar', [MeController::class, 'publicAvatar']);

Route::middleware('throttle:analytics')->group(function () {
    Route::post('/analytics/events', [AnalyticsController::class, 'ingest'])->middleware('jwt:optional');
    Route::delete('/analytics/installs/{installId}', [AnalyticsController::class, 'erase']);
    // The app's daily check-in: notifications sent from the panel, and the sign of life that tells removals apart.
    Route::get('/inbox', [\App\Http\Controllers\InboxController::class, 'inbox']);
    Route::post('/inbox/{id}/opened', [\App\Http\Controllers\InboxController::class, 'opened']);
});
// A reader's public page (from Ã‚Â«Ã™Â¾Ã˜Â±Ã™â€¦Ã˜Â·Ã˜Â§Ã™â€žÃ˜Â¹Ã™â€¡Ã¢â‚¬Å’Ã˜ÂªÃ˜Â±Ã›Å’Ã™â€ Ã¢â‚¬Å’Ã™â€¡Ã˜Â§Ã‚Â», reviews, the readers of a book): open to everyone, like the list
// that leads to it; following them still needs an account.
Route::post('/me/published-books', [CatalogController::class, 'publishReaderBook'])->middleware(['jwt:upload', 'throttle:3,1']);
Route::patch('/me/published-books/{id}', [CatalogController::class, 'editReaderBook'])->middleware('jwt')->whereUuid('id');
Route::get('/me/published-books/capabilities', fn () => response()->json(['sales' => true]))->middleware('jwt');
Route::get('/users/{username}', [ActivityController::class, 'reader'])->middleware('jwt:lenient');
Route::get('/books/{id}/highlights', \App\Http\Controllers\PublicHighlightController::class)
    ->middleware(['jwt:lenient', 'throttle:60,1']);
// Readers' reviews of store books: open to everyone; writing one needs an account.
Route::get('/books/{id}/reviews', [\App\Http\Controllers\BookReviewController::class, 'index'])->middleware('jwt:lenient');
Route::middleware(['jwt', 'throttle:analytics'])->group(function () {
    Route::put('/books/{id}/reviews/mine', [\App\Http\Controllers\BookReviewController::class, 'save']);
    Route::delete('/books/{id}/reviews/mine', [\App\Http\Controllers\BookReviewController::class, 'delete']);
    Route::post('/book-reviews/{reviewId}/report', [\App\Http\Controllers\BookReviewController::class, 'report']);
});
// A reader's opinion (the periodic survey or Settings), with or without an account.
Route::post('/feedback', [\App\Http\Controllers\FeedbackController::class, 'store'])->middleware(['jwt:lenient', 'throttle:analytics']);
// Ã‚Â«Ã™Â¾Ã˜Â±Ã™â€¦Ã˜Â·Ã˜Â§Ã™â€žÃ˜Â¹Ã™â€¡Ã¢â‚¬Å’Ã˜ÂªÃ˜Â±Ã›Å’Ã™â€ Ã¢â‚¬Å’Ã™â€¡Ã˜Â§Ã‚Â»: open to everyone; the signed-in reader also learns their own place.
Route::get('/leaderboard', [\App\Http\Controllers\LeaderboardController::class, 'show'])->middleware('jwt:lenient');

// ---------------------------------------------------------------- payment gateway callbacks (authenticated by verification)
Route::post('/test/sep/return', [\App\Http\Controllers\SepTestCheckoutController::class, 'returned'])->middleware('throttle:callback');
Route::middleware('throttle:callback')->prefix('payments')->group(function () {
    Route::get('/callback/{provider}', [PaymentCallbackController::class, 'callback']);
    Route::post('/webhooks/{provider}', [PaymentCallbackController::class, 'webhook']);
});
Route::get('/payments/sandbox/pay/{reference}', [SandboxGatewayController::class, 'page']);

// ---------------------------------------------------------------- Ã‚Â«Ã˜ÂµÃ˜Â¯Ã˜Â§Ã™â€¡Ã˜Â§Ã‚Â»: recorded audiobooks, explore, community
Route::middleware('jwt:optional')->group(function () {
    Route::get('/voices/categories', [\App\Http\Controllers\VoiceController::class, 'categories']);
    Route::get('/explore', [\App\Http\Controllers\VoiceController::class, 'explore']);
    Route::get('/explore/categories/{slug}', [\App\Http\Controllers\VoiceController::class, 'category']);
    Route::get('/voices/search', [\App\Http\Controllers\VoiceController::class, 'search']);
    Route::get('/creators/{username}', [\App\Http\Controllers\VoiceController::class, 'creator']);
    Route::get('/voices/{id}', [\App\Http\Controllers\VoiceController::class, 'show']);
    Route::get('/voices/{id}/cover', [\App\Http\Controllers\VoiceController::class, 'cover']);
    Route::get('/voices/{id}/chapters/{chapterId}/stream', [\App\Http\Controllers\VoiceController::class, 'stream']);
    Route::get('/voices/{id}/comments', [\App\Http\Controllers\VoiceController::class, 'comments']);
});
Route::middleware('jwt')->group(function () {
    Route::get('/me/voices', [\App\Http\Controllers\VoiceController::class, 'mine']);
    Route::put('/me/voices/order', [\App\Http\Controllers\VoiceController::class, 'reorderMine']);
    Route::post('/voices', [\App\Http\Controllers\VoiceController::class, 'create']);
    Route::patch('/voices/{id}', [\App\Http\Controllers\VoiceController::class, 'update']);
    Route::delete('/voices/{id}', [\App\Http\Controllers\VoiceController::class, 'delete']);
    Route::put('/voices/{id}/chapters/order', [\App\Http\Controllers\VoiceController::class, 'reorder']);
    Route::patch('/voices/{id}/chapters/{chapterId}', [\App\Http\Controllers\VoiceController::class, 'renameChapter']);
    Route::delete('/voices/{id}/chapters/{chapterId}', [\App\Http\Controllers\VoiceController::class, 'deleteChapter']);
    Route::post('/voices/{id}/publish', [\App\Http\Controllers\VoiceController::class, 'publish']);
    Route::post('/voices/{id}/unpublish', [\App\Http\Controllers\VoiceController::class, 'unpublish']);
    Route::post('/voices/{id}/listen', [\App\Http\Controllers\VoiceController::class, 'listen']);
    Route::post('/voices/{id}/like', [\App\Http\Controllers\VoiceController::class, 'like'])->middleware('throttle:analytics');
    Route::delete('/voices/{id}/like', [\App\Http\Controllers\VoiceController::class, 'unlike'])->middleware('throttle:analytics');
    Route::get('/me/voice-activity', [\App\Http\Controllers\VoiceController::class, 'activity']);
    Route::post('/me/voice-activity/read', [\App\Http\Controllers\VoiceController::class, 'activityRead']);
    Route::get('/me/creator-stats', [\App\Http\Controllers\VoiceController::class, 'creatorStats']);
    Route::post('/voices/{id}/comments', [\App\Http\Controllers\VoiceController::class, 'comment']);
    Route::delete('/voices/{id}/comments/{commentId}', [\App\Http\Controllers\VoiceController::class, 'deleteComment']);
    Route::post('/reports', [\App\Http\Controllers\VoiceController::class, 'report']);
    Route::get('/me/earnings', [\App\Http\Controllers\ReferralController::class, 'earnings']);
    Route::get('/me/business', [\App\Http\Controllers\BusinessController::class, 'show']);
    Route::patch('/me/business', [\App\Http\Controllers\BusinessController::class, 'update']);
    Route::put('/me/business/enabled', [\App\Http\Controllers\BusinessController::class, 'enable']);
    Route::put('/me/business/payout', [\App\Http\Controllers\BusinessController::class, 'payout']);
    Route::post('/me/dashboard-link', [\App\Http\Controllers\BusinessController::class, 'dashboardLink'])->middleware('throttle:purchase');
    Route::get('/me/referral', [\App\Http\Controllers\ReferralController::class, 'show']);
    Route::post('/me/referral/redeem', [\App\Http\Controllers\ReferralController::class, 'redeem'])->middleware('throttle:purchase');
});

// ---------------------------------------------------------------- premium membership (the installation, or the account)
Route::middleware('jwt:optional')->prefix('premium')->group(function () {
    Route::get('/', [\App\Http\Controllers\PremiumController::class, 'show']);
    Route::post('/purchase', [\App\Http\Controllers\PremiumController::class, 'purchase'])->middleware('throttle:premium');
});
Route::get('/premium/callback/{provider}', [\App\Http\Controllers\PremiumController::class, 'callback'])->middleware('throttle:callback');
Route::get('/premium/sep/start', [\App\Http\Controllers\PremiumController::class, 'sepStart'])->middleware('throttle:callback');
Route::post('/premium/sep/return', [\App\Http\Controllers\PremiumController::class, 'sepReturn'])->middleware('throttle:callback');
Route::post('/payments/sandbox/pay/{reference}/complete', [SandboxGatewayController::class, 'complete']);

// ---------------------------------------------------------------- files from the app
// Big files come in pieces (POST /uploads/chunk, a few MB each, every piece retried on its own), and the form then
// names the finished upload as "file__upload" (see AssembleChunkedUploads). A whole file in one request still works;
// its token may have expired on the way (jwt:upload).
Route::middleware(['jwt:upload', 'chunked'])->group(function () {
    Route::post('/uploads/chunk', [\App\Http\Controllers\UploadController::class, 'chunk']);
    Route::post('/voices/{id}/cover', [\App\Http\Controllers\VoiceController::class, 'uploadCover']);
    Route::post('/voices/{id}/chapters', [\App\Http\Controllers\VoiceController::class, 'addChapter']);
    Route::post('/me/avatar', [MeController::class, 'avatar']);
});

// ---------------------------------------------------------------- signed-in readers
Route::middleware('jwt')->group(function () {
    Route::get('/me', [MeController::class, 'me']);
    Route::patch('/me', [MeController::class, 'patch']);

    Route::middleware('throttle:purchase')->group(function () {
        Route::post('/orders', [OrderController::class, 'create']);
        Route::post('/orders/{id}/pay', [OrderController::class, 'pay']);
    });
    Route::get('/orders/{id}', [OrderController::class, 'get']);
    Route::get('/me/orders', [OrderController::class, 'myOrders']);
    Route::get('/payments/providers', [OrderController::class, 'providers']);

    Route::get('/me/purchases', [LibraryAccessController::class, 'purchases']);
    Route::get('/books/{id}/access', [LibraryAccessController::class, 'access']);

    Route::get('/books/{id}/audio/progress', [MediaController::class, 'progress']);
    Route::put('/books/{id}/audio/progress', [MediaController::class, 'saveProgress']);
    Route::get('/me/listening', [MediaController::class, 'listening']);

    Route::put('/books/{id}/preparations/{language}', \App\Http\Controllers\PreparationRequestController::class)->middleware('throttle:30,1');
    Route::get('/library', [ActivityController::class, 'library']);
    Route::post('/library', [ActivityController::class, 'add']);
    Route::patch('/library/{id}', [ActivityController::class, 'patch']);
    Route::delete('/library/{id}', [ActivityController::class, 'remove']);
    Route::post('/sessions', [ActivityController::class, 'sessions']);
    Route::get('/me/stats', [ActivityController::class, 'stats']);
    Route::post('/users/{id}/follow', [ActivityController::class, 'follow']);
    Route::delete('/users/{id}/follow', [ActivityController::class, 'unfollow']);
    Route::get('/feed', [ActivityController::class, 'feed']);
    Route::get('/books/{id}/readers', [ActivityController::class, 'readers']);
    Route::get('/me/received-activity', \App\Http\Controllers\ReceivedActivityController::class);
    Route::post('/highlights/{id}/like', [\App\Http\Controllers\PublicHighlightController::class, 'like'])->middleware('throttle:60,1');
    Route::post('/books/{id}/highlights', \App\Http\Controllers\PublicHighlightController::class)->middleware('throttle:60,1');
    Route::get('/me/coreading/invitations', [\App\Http\Controllers\CoreadingController::class, 'invitations']);
    Route::get('/me/coreading/books', [\App\Http\Controllers\CoreadingController::class, 'myBooks']);
    Route::match(['get', 'post'], '/books/{id}/coreading', \App\Http\Controllers\CoreadingController::class);
    Route::get('/coreading/{group}/messages', \App\Http\Controllers\CoreadingMessagesController::class);
    Route::post('/coreading/{group}/messages', \App\Http\Controllers\CoreadingMessagesController::class)->middleware('throttle:30,1');
});

// ---------------------------------------------------------------- publishing books with an API token
// A token made in the admin panel (Developer page; the same tokens as the MCP server): "Authorization: Bearer vrg_Ã¢â‚¬Â¦".
// Only the books of the store: make one, send its PDF, other languages and cover, publish. Nothing else of /admin.
Route::middleware(['developer', 'admin', 'throttle:publish'])->prefix('publish')->group(function () {
    Route::get('/books/{id}/editions/{edition}/languages/{language}/files', [\App\Http\Controllers\StudioFilesController::class, 'index']);
    Route::post('/books/{id}/editions/{edition}/languages/{language}/files/{name}/{sha256}', [\App\Http\Controllers\StudioFilesController::class, 'upload'])->middleware('chunked');
    Route::post('/studio-files/chunk', [\App\Http\Controllers\UploadController::class, 'chunk']);
    Route::get('/books/{id}/editions/{edition}/languages/{language}/files/{name}/{sha256}', [\App\Http\Controllers\StudioFilesController::class, 'download']);


    Route::get('/studio-tasks/status', [\App\Http\Controllers\StudioTaskController::class, 'status']);
    Route::get('/studio-reader-posters', [\App\Http\Controllers\StudioReaderPosterController::class, 'index']);
    Route::post('/studio-reader-posters/{id}', [\App\Http\Controllers\StudioReaderPosterController::class, 'store'])->whereUuid('id');
    Route::get('/books/{id}/studio-research-source', [\App\Http\Controllers\StudioTaskController::class, 'researchSource'])->whereUuid('id');
    Route::post('/studio-gutenberg-categories', \App\Http\Controllers\StudioGutenbergCategoriesController::class);
    Route::get('/studio-gutenberg-backfill', [\App\Http\Controllers\StudioGutenbergBackfillController::class, 'index']);
    Route::post('/studio-gutenberg-backfill/{id}', [\App\Http\Controllers\StudioGutenbergBackfillController::class, 'store'])->whereUuid('id');
    Route::get('/studio-processes/{stage}/prompt', [\App\Http\Controllers\StudioTaskController::class, 'prompt']);
    Route::post('/studio-text-results', \App\Http\Controllers\StudioTextBatchController::class);
    Route::post('/studio-tasks/claim', \App\Http\Controllers\StudioTaskController::class);

    Route::post('/books/{id}/studio-work', \App\Http\Controllers\StudioBookWorkController::class)
        ->withoutMiddleware('throttle:publish')->middleware('throttle:studio-work')->whereUuid('id');
    Route::get('/books/{id}/studio-stage-results', [\App\Http\Controllers\StudioStageResultController::class, 'index'])->whereUuid('id');
    Route::post('/books/{id}/studio-stage-results', [\App\Http\Controllers\StudioStageResultController::class, 'store'])->whereUuid('id');
    Route::get('/studio-profile', fn (\Illuminate\Http\Request $request) => response()->json([
        'uiAccess' => $request->attributes->get('studio_ui'),
    ])->header('Cache-Control', 'no-store'));
    Route::post('/translation-reservations', [\App\Http\Controllers\TranslationReservationController::class, 'claim']);
    Route::post('/translation-reservations/{id}/output', [\App\Http\Controllers\TranslationReservationController::class, 'upload']);
    Route::get('/books', [AdminController::class, 'list']);
    Route::post('/books', [AdminController::class, 'create']);
    Route::get('/books/{id}', [AdminController::class, 'get']);
    Route::put('/books/{id}', [AdminController::class, 'update']);
    Route::post('/books/{id}/content', [AdminController::class, 'uploadPdf']);
    Route::post('/books/{id}/editions', [AdminController::class, 'uploadEdition']);
    Route::delete('/books/{id}/editions/{language}', [AdminController::class, 'removeEdition']);
    Route::post('/books/{id}/cover', [AdminController::class, 'uploadCover']);
    Route::post('/books/{id}/posters', [AdminController::class, 'uploadPoster']);
    Route::post('/books/{id}/publish', [AdminController::class, 'publish']);
    Route::post('/books/{id}/unpublish', [AdminController::class, 'unpublish']);
    Route::get('/categories', [\App\Http\Controllers\CatalogController::class, 'categories']);
});

// ---------------------------------------------------------------- VaraghStudio (the desktop publishing program)
// A studio token from the admin panel (Developer page, Ã‚Â«Ã˜ÂªÃ™Ë†ÃšÂ©Ã™â€  Ã˜Â§Ã˜Â³Ã˜ÂªÃ™Ë†Ã˜Â¯Ã›Å’Ã™Ë†Ã‚Â»): "Authorization: Bearer vst_Ã¢â‚¬Â¦". It opens only
// these routes; developer tokens and sign-in tokens are refused here, and a studio token opens nothing else.
// Big files may come in pieces (POST /studio/uploads/chunk, then "file__upload" = the returned token), as from the app.
Route::middleware(\App\Http\Middleware\StudioTokenAuth::class)->prefix('studio')->group(function () {
    Route::middleware('throttle:publish')->group(function () {
        Route::post('/translation-reservations', [\App\Http\Controllers\TranslationReservationController::class, 'claim']);
        Route::post('/translation-reservations/{id}/output', [\App\Http\Controllers\TranslationReservationController::class, 'upload']);
        Route::post('/books', [\App\Http\Controllers\StudioController::class, 'create']);
        Route::get('/books/{id}', [\App\Http\Controllers\StudioController::class, 'show']);
        Route::post('/books/{id}/access', [\App\Http\Controllers\StudioController::class, 'access']);
        Route::post('/books/{id}/publish', [\App\Http\Controllers\StudioController::class, 'publish']);
        Route::get('/categories', [\App\Http\Controllers\CatalogController::class, 'categories']);
    });
    Route::middleware(['throttle:publish', 'chunked'])->group(function () {
        Route::post('/books/{id}/pdf', [\App\Http\Controllers\StudioController::class, 'uploadPdf']);
        Route::post('/books/{id}/cover', [\App\Http\Controllers\StudioController::class, 'uploadCover']);
        Route::post('/books/{id}/editions', [\App\Http\Controllers\StudioController::class, 'uploadEdition']);
    });
    Route::post('/uploads/chunk', [\App\Http\Controllers\UploadController::class, 'chunk']); // many small pieces: not throttled per book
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
    Route::post('/books/access', [AdminController::class, 'access']);
    Route::get('/users', [AdminController::class, 'users']);
    Route::patch('/users/{id}', [AdminController::class, 'updateUser']);

    Route::post('/books/{id}/content', [AdminController::class, 'uploadPdf']);
    Route::delete('/books/{id}/content', [AdminController::class, 'removePdf']);
    Route::post('/books/{id}/editions', [AdminController::class, 'uploadEdition']);
    Route::post('/books/{id}/posters', [AdminController::class, 'uploadPoster']);
    Route::delete('/books/{id}/posters/{language}', [AdminController::class, 'removePoster']);
    Route::delete('/books/{id}/editions/{language}', [AdminController::class, 'removeEdition']);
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

Route::post('/deployment/code', \App\Http\Controllers\CodeDeploymentController::class)->middleware('throttle:3,1');
