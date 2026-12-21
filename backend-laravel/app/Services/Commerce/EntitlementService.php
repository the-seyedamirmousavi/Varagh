<?php

namespace App\Services\Commerce;

use App\Models\Book;
use App\Models\Entitlement;
use App\Models\User;
use App\Services\AuditService;
use App\Services\Catalog\CatalogService;
use App\Support\ApiException;
use App\Support\CurrentInstall;
use App\Support\Util;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Access policy:
 *  - A verified purchase (or a zero-price claim, or an admin grant) creates an ACTIVE entitlement to the
 *    whole book: its PDF and its audiobook, if any.
 *  - Entitlements survive logout, reinstall and new devices; they live only on the server.
 *  - They also survive the book being unpublished or archived: a buyer keeps what they bought.
 *  - A refund or dispute REVOKES the entitlement immediately; the next library refresh makes the app
 *    delete its local copy. A later successful purchase re-activates the same row.
 *  - Admins can grant and revoke manually; every change is audited.
 *  - An admin can also BLOCK a reader from a book: no access (even to a free book), no buying or claiming it again,
 *    until the admin unblocks. Unlike a revoke (which a new purchase undoes), only an unblock lifts a block.
 */
class EntitlementService
{
    public function __construct(private readonly AuditService $audit)
    {
    }

    public function hasAccess(string $userId, string $bookId): bool
    {
        return Entitlement::where('user_id', $userId)->where('book_id', $bookId)->where('status', 'ACTIVE')->exists();
    }

    /** For admin actions that must not silently do nothing: refuses to give a book to a reader who is blocked from it. */
    public function assertNotBlocked(string $userId, string $bookId): void
    {
        if ($this->isBlocked($userId, $bookId)) {
            throw ApiException::conflict('ACCESS_BLOCKED', 'دسترسی این کاربر به این کتاب بسته است؛ اول بسته‌بودنش را بردارید.');
        }
    }

    public function isBlocked(string $userId, string $bookId): bool
    {
        return Entitlement::where('user_id', $userId)->where('book_id', $bookId)->where('status', 'BLOCKED')->exists();
    }

    /**
     * Closes a reader's access to a book by hand. Works for books they own and for ones they do not (a free book
     * has no entitlement: a BLOCKED row is created). Idempotent.
     */
    public function block(string $adminId, string $userId, string $bookId, ?string $reason): Entitlement
    {
        $this->find($bookId);
        $reason = $reason === null || trim($reason) === '' ? null : mb_substr(trim($reason), 0, 200);
        $e = Entitlement::where('user_id', $userId)->where('book_id', $bookId)->first();
        if ($e === null) {
            $e = Entitlement::create([
                'user_id' => $userId, 'book_id' => $bookId, 'order_id' => null, 'source' => 'ADMIN_BLOCK',
                'status' => 'BLOCKED', 'granted_at' => Carbon::now(), 'revoked_at' => Carbon::now(), 'revoke_reason' => $reason,
            ]);
        } elseif ($e->status !== 'BLOCKED') {
            $e->fill(['status' => 'BLOCKED', 'blocked_from' => $e->status, 'revoked_at' => Carbon::now(), 'revoke_reason' => $reason])->save();
        } else {
            return $e;
        }
        $this->audit->admin($adminId, 'ENTITLEMENT_BLOCKED', 'Entitlement', $e->id, "user={$userId} book={$bookId}");

        return $e;
    }

    /**
     * Lifts a block. What the reader had before comes back: a gift is active again, a gift taken back or a refunded
     * purchase stays revoked, and a block placed on a book they never owned simply disappears.
     */
    public function unblock(string $adminId, string $userId, string $bookId): void
    {
        $e = Entitlement::where('user_id', $userId)->where('book_id', $bookId)->where('status', 'BLOCKED')->first();
        if ($e === null) {
            return;
        }
        $refunded = $e->blocked_from === 'REVOKED'
            || ($e->order_id !== null && DB::table('orders')->where('id', $e->order_id)->whereIn('status', ['REFUNDED', 'DISPUTED'])->exists());
        if ($e->source === 'ADMIN_BLOCK') {
            $e->delete();
        } else {
            $e->fill([
                'status' => $refunded ? 'REVOKED' : 'ACTIVE',
                'revoked_at' => $refunded ? $e->revoked_at : null,
                'revoke_reason' => $refunded ? $e->revoke_reason : null,
                'blocked_from' => null,
            ])->save();
        }
        $this->audit->admin($adminId, 'ENTITLEMENT_UNBLOCKED', 'Entitlement', $e->id, "user={$userId} book={$bookId}");
    }

    /** @return list<array{bookId: string, title: ?string, status: string, source: string, grantedAt: ?int, revokedAt: ?int, reason: ?string}> */
    public function listForUser(string $userId): array
    {
        return Entitlement::where('user_id', $userId)->orderByDesc('granted_at')->get()->map(fn (Entitlement $e) => [
            'bookId' => $e->book_id, 'title' => Book::whereKey($e->book_id)->value('title'), 'status' => $e->status, 'source' => $e->source,
            'grantedAt' => Util::ms($e->granted_at), 'revokedAt' => Util::ms($e->revoked_at), 'reason' => $e->revoke_reason,
        ])->all();
    }

    /** @return list<array{userId: string, user: ?string, status: string, source: string, grantedAt: ?int, reason: ?string}> */
    public function listForBook(string $bookId, int $limit = 100): array
    {
        $rows = Entitlement::where('book_id', $bookId)->orderByDesc('granted_at')->limit($limit)->get();
        $users = User::whereIn('id', $rows->pluck('user_id'))->get()->keyBy('id');

        return $rows->map(fn (Entitlement $e) => [
            'userId' => $e->user_id, 'user' => $users[$e->user_id]?->email ?? $users[$e->user_id]?->username, 'status' => $e->status,
            'source' => $e->source, 'grantedAt' => Util::ms($e->granted_at), 'reason' => $e->revoke_reason,
        ])->all();
    }

    /**
     * The gate in front of every content and audio endpoint. Strangers get 404 for books they cannot see
     * at all (drafts); a gold book needs a gold member (403 GOLD_ONLY otherwise). Books bought before books
     * stopped being sold stay with their readers.
     */
    public function requireAccess(string $userId, string $bookId): Book
    {
        $book = $this->find($bookId);
        if (! $book->requiresGoldMembership() && $this->hasAccess($userId, $bookId)) {
            return $book;
        }
        $visible = $book->isPublishedInStore() || CatalogService::canPreviewBook($book, $userId);
        if (! $this->isBlocked($userId, $bookId) && $visible
            && ($userId === $book->user_publisher_id || (! $book->requiresPurchase()
                && (! $book->isGold() || app(PremiumService::class)->isActive(CurrentInstall::id(), $userId))))) {
            return $book;
        }
        if ($this->isBlocked($userId, $bookId)) {
            throw ApiException::forbidden('ACCESS_BLOCKED', 'Access to this book has been closed for your account');
        }
        if (! $visible) {
            throw ApiException::notFound('BOOK_NOT_FOUND', 'Book not found');
        }
        throw ApiException::forbidden($book->requiresPurchase() ? 'PURCHASE_REQUIRED' : 'GOLD_ONLY', 'Access to this book requires an entitlement');
    }

    /**
     * Like requireAccess but for endpoints that may be called without signing in: a published free book is open
     * to everybody while varagh.auth.login_required is off. A gold book needs a signed-in gold member: anonymous
     * callers get 401 (not 403) so the app knows to sign in.
     */
    public function requireAccessOrFree(?string $userId, string $bookId): Book
    {
        $book = $this->find($bookId);
        if ($userId !== null && ! $book->requiresGoldMembership() && $this->hasAccess($userId, $bookId)) {
            return $book;
        }
        if ($userId !== null && $this->isBlocked($userId, $bookId)) {
            throw ApiException::forbidden('ACCESS_BLOCKED', 'Access to this book has been closed for your account');
        }
        if (! $book->isPublishedInStore() && ! CatalogService::canPreviewBook($book, $userId)) {
            throw ApiException::notFound('BOOK_NOT_FOUND', 'Book not found');
        }
        if ($book->requiresPurchase()) {
            if ($userId !== null && $userId === $book->user_publisher_id) {
                return $book;
            }
            if ($userId === null) {
                throw ApiException::unauthorized('UNAUTHORIZED', 'Sign in to purchase this book');
            }
            throw ApiException::forbidden('PURCHASE_REQUIRED', 'Purchase this book to read it');
        }
        $open = $userId !== null || ! config('varagh.auth.login_required');
        if (! $book->isGold() && $open) {
            return $book;
        }
        if ($userId === null) {
            throw ApiException::unauthorized('UNAUTHORIZED', 'Sign in to access this book');
        }
        if (app(\App\Services\Commerce\PremiumService::class)->isActive(CurrentInstall::id(), $userId)) {
            return $book;
        }
        throw ApiException::forbidden('GOLD_ONLY', 'This book is for gold members');
    }

    /** Idempotent: an existing ACTIVE entitlement is returned unchanged; a REVOKED one is re-activated. */
    public function grant(string $userId, string $bookId, ?string $orderId, string $source): Entitlement
    {
        $now = Carbon::now();
        $existing = Entitlement::where('user_id', $userId)->where('book_id', $bookId)->first();
        if ($existing !== null) {
            if ($existing->isActive()) {
                return $existing;
            }
            if ($existing->status === 'BLOCKED') {
                // A block outlives payments that complete later and any other automatic grant; only an unblock lifts it.
                $this->audit->system('ENTITLEMENT_GRANT_SKIPPED_BLOCKED', 'Entitlement', $existing->id, "user={$userId} book={$bookId} source={$source}");

                return $existing;
            }
            $existing->fill([
                'status' => 'ACTIVE', 'source' => $source, 'order_id' => $orderId, 'granted_at' => $now,
                'revoked_at' => null, 'revoke_reason' => null,
            ])->save();
            $this->audit->system('ENTITLEMENT_REACTIVATED', 'Entitlement', $existing->id, "user={$userId} book={$bookId}");

            return $existing;
        }
        $e = Entitlement::create([
            'user_id' => $userId, 'book_id' => $bookId, 'order_id' => $orderId, 'source' => $source,
            'status' => 'ACTIVE', 'granted_at' => $now,
        ]);
        $this->audit->system('ENTITLEMENT_GRANTED', 'Entitlement', $e->id, "user={$userId} book={$bookId} source={$source}");

        return $e;
    }

    public function revoke(string $userId, string $bookId, ?string $reason): void
    {
        $e = Entitlement::where('user_id', $userId)->where('book_id', $bookId)->first();
        if ($e !== null) {
            $this->revokeEntitlement($e, $reason);
        }
    }

    /** Revokes whatever the given order granted (used by refunds and disputes). */
    public function revokeForOrder(string $orderId, ?string $reason): void
    {
        Entitlement::where('order_id', $orderId)->get()->each(fn (Entitlement $e) => $this->revokeEntitlement($e, $reason));
    }

    private function revokeEntitlement(Entitlement $e, ?string $reason): void
    {
        if (! $e->isActive()) {
            return;
        }
        $e->fill([
            'status' => 'REVOKED', 'revoked_at' => Carbon::now(),
            'revoke_reason' => $reason === null ? null : mb_substr($reason, 0, 200),
        ])->save();
        $this->audit->system('ENTITLEMENT_REVOKED', 'Entitlement', $e->id, "user={$e->user_id} book={$e->book_id}");
    }

    private function find(string $bookId): Book
    {
        $book = Str::isUuid($bookId) ? Book::find($bookId) : null;

        return $book ?? throw ApiException::notFound('BOOK_NOT_FOUND', 'Book not found');
    }
}
