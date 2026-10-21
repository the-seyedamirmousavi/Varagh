<?php

use App\Http\Controllers\Panel\DeveloperPanelController;
use App\Http\Controllers\Panel\DiscountPanelController;
use App\Http\Controllers\Panel\PanelController;
use Illuminate\Support\Facades\Route;

/*
 * The admin panel: server-rendered pages for everything the admin API can do (books, files, audio, prices,
 * categories, orders and refunds, readers, analytics, automatic import). It uses the same services as the API.
 */
Route::redirect('/', '/admin');

Route::prefix('admin')->name('panel.')->group(function () {
    Route::get('/login', [PanelController::class, 'loginForm'])->name('login');
    Route::post('/login', [PanelController::class, 'login'])->middleware('throttle:auth')->name('login.submit');
    Route::post('/setup', [PanelController::class, 'setup'])->middleware('throttle:auth')->name('setup');

    Route::middleware('panel')->group(function () {
        Route::post('/logout', [PanelController::class, 'logout'])->name('logout');
        Route::get('/', [PanelController::class, 'dashboard'])->name('dashboard');

        Route::get('/books', [PanelController::class, 'books'])->name('books');
        Route::post('/books/prices', [PanelController::class, 'prices'])->name('books.prices');
        Route::get('/books/create', [PanelController::class, 'createBook'])->name('books.create');
        Route::post('/books', [PanelController::class, 'storeBook'])->name('books.store');
        Route::get('/books/{id}/edit', [PanelController::class, 'editBook'])->name('books.edit');
        Route::post('/books/{id}', [PanelController::class, 'updateBook'])->name('books.update');
        Route::post('/books/{id}/status/{action}', [PanelController::class, 'bookStatus'])->name('books.status');
        Route::post('/books/{id}/delete', [PanelController::class, 'deleteBook'])->name('books.delete');
        Route::post('/books/{id}/pdf', [PanelController::class, 'uploadPdf'])->name('books.pdf');
        Route::post('/books/{id}/pdf/remove', [PanelController::class, 'removePdf'])->name('books.pdf.remove');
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

        Route::get('/orders', [PanelController::class, 'orders'])->name('orders');
        Route::post('/orders/{id}/refund', [PanelController::class, 'refund'])->name('orders.refund');
        Route::post('/entitlements', [PanelController::class, 'grant'])->name('entitlements.grant');
        Route::post('/entitlements/{userId}/{bookId}/revoke', [PanelController::class, 'revoke'])->name('entitlements.revoke');

        Route::get('/users', [PanelController::class, 'users'])->name('users');
        Route::get('/users/{id}', [PanelController::class, 'showUser'])->name('users.show');
        Route::post('/users/{id}', [PanelController::class, 'updateUser'])->name('users.update');
        Route::post('/users/{id}/block', [PanelController::class, 'blockAccess'])->name('users.block');
        Route::post('/users/{id}/revoke', [PanelController::class, 'revokeAccess'])->name('users.revoke');
        Route::post('/users/{id}/unblock', [PanelController::class, 'unblockAccess'])->name('users.unblock');
        Route::post('/users/{id}/grant', [PanelController::class, 'grantAccess'])->name('users.grant');

        Route::get('/discounts', [DiscountPanelController::class, 'index'])->name('discounts');
        Route::get('/discounts/new', [DiscountPanelController::class, 'create'])->name('discounts.create');
        Route::post('/discounts', [DiscountPanelController::class, 'store'])->name('discounts.store');
        Route::post('/discounts/preview', [DiscountPanelController::class, 'preview'])->name('discounts.preview');
        Route::get('/discounts/{id}', [DiscountPanelController::class, 'edit'])->name('discounts.edit');
        Route::post('/discounts/{id}', [DiscountPanelController::class, 'update'])->name('discounts.update');
        Route::post('/discounts/{id}/toggle', [DiscountPanelController::class, 'toggle'])->name('discounts.toggle');
        Route::post('/discounts/{id}/delete', [DiscountPanelController::class, 'delete'])->name('discounts.delete');

        Route::get('/developer', [DeveloperPanelController::class, 'index'])->name('developer');
        Route::post('/developer/tokens', [DeveloperPanelController::class, 'create'])->name('developer.tokens.create');
        Route::post('/developer/tokens/{id}/revoke', [DeveloperPanelController::class, 'revoke'])->name('developer.tokens.revoke');

        Route::get('/analytics', [PanelController::class, 'analytics'])->name('analytics');
        Route::get('/analytics/screens', [PanelController::class, 'analyticsScreens'])->name('analytics.screens');
        Route::get('/analytics/installs', [PanelController::class, 'analyticsInstalls'])->name('analytics.installs');
        Route::get('/analytics/installs/{installId}', [PanelController::class, 'analyticsInstall'])->name('analytics.install');
        Route::get('/analytics/events', [PanelController::class, 'analyticsEvents'])->name('analytics.events');
        Route::get('/analytics/reading', [PanelController::class, 'analyticsReading'])->name('analytics.reading');
        Route::get('/analytics/reading/export', [PanelController::class, 'analyticsReadingExport'])->name('analytics.reading.export');
        Route::get('/analytics/export', [PanelController::class, 'analyticsExport'])->name('analytics.export');
    });
});
