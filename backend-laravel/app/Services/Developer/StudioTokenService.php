<?php

namespace App\Services\Developer;

use App\Models\StudioToken;
use App\Models\User;
use App\Services\AuditService;
use App\Support\ApiException;
use Carbon\Carbon;
use Illuminate\Support\Str;

/**
 * Tokens for VaraghStudio, the desktop program that publishes books. Kept apart from the developer tokens on purpose:
 * a developer token also opens the MCP server (analytics, request logs, who may read what), while a studio token
 * opens only /v1/studio (make a book, send its files, set FREE/GOLD, publish). Only an administrator can make one,
 * it is shown once and stored as a SHA-256 hash, and it stops working when it is revoked, expires, or its owner
 * stops being an enabled administrator.
 */
class StudioTokenService
{
    public const PREFIX = 'vst_';

    public function __construct(private readonly AuditService $audit)
    {
    }

    /** @return array{token: string, model: StudioToken} the token in clear text, the only time it exists */
    public function create(string $adminId, string $name, ?int $days): array
    {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 100) {
            throw ApiException::invalid('INVALID_NAME', 'یک نام کوتاه برای توکن بنویسید (مثلاً «استودیوی لپ‌تاپ»).');
        }
        if ($days !== null && ($days < 1 || $days > 3650)) {
            throw ApiException::invalid('INVALID_EXPIRY', 'مدت اعتبار باید بین ۱ تا ۳۶۵۰ روز باشد.');
        }
        $plain = self::PREFIX.Str::random(40);
        $now = Carbon::now();
        $model = StudioToken::create([
            'user_id' => $adminId, 'name' => $name, 'token_hash' => hash('sha256', $plain), 'prefix' => substr($plain, 0, 10),
            'created_at' => $now, 'expires_at' => $days === null ? null : $now->copy()->addDays($days),
        ]);
        $this->audit->admin($adminId, 'STUDIO_TOKEN_CREATED', 'StudioToken', $model->id, $name);

        return ['token' => $plain, 'model' => $model];
    }

    public function revoke(string $adminId, string $id): void
    {
        $t = (Str::isUuid($id) ? StudioToken::find($id) : null) ?? throw ApiException::notFound('TOKEN_NOT_FOUND', 'توکن پیدا نشد.');
        if ($t->revoked_at === null) {
            $t->revoked_at = Carbon::now();
            $t->save();
            $this->audit->admin($adminId, 'STUDIO_TOKEN_REVOKED', 'StudioToken', $t->id, $t->name);
        }
    }

    /** @return list<array> every token (none of them readable again), newest first */
    public function list(): array
    {
        $owners = User::whereIn('id', StudioToken::pluck('user_id'))->pluck('email', 'id');

        return StudioToken::orderByDesc('created_at')->get()->map(fn (StudioToken $t) => [
            'id' => $t->id, 'name' => $t->name, 'prefix' => $t->prefix, 'owner' => $owners[$t->user_id] ?? null,
            'createdAt' => $t->created_at, 'expiresAt' => $t->expires_at, 'lastUsedAt' => $t->last_used_at, 'revokedAt' => $t->revoked_at,
            'state' => $t->revoked_at !== null ? 'REVOKED' : ($t->expires_at !== null && $t->expires_at->isPast() ? 'EXPIRED' : 'ACTIVE'),
        ])->all();
    }

    /** The token, or null when it is unknown, revoked, expired or its owner is no longer an enabled administrator. */
    public function authenticate(string $plain): ?StudioToken
    {
        if (! str_starts_with($plain, self::PREFIX)) {
            return null;
        }
        $t = StudioToken::where('token_hash', hash('sha256', $plain))->first();
        if ($t === null || $t->revoked_at !== null || ($t->expires_at !== null && $t->expires_at->isPast())) {
            return null;
        }
        $user = User::find($t->user_id);
        if ($user === null || ! $user->enabled || ! $user->isAdmin()) {
            return null;
        }
        if ($t->last_used_at === null || $t->last_used_at->diffInSeconds(Carbon::now(), true) > 60) {
            $t->last_used_at = Carbon::now();
            $t->save();
        }

        return $t;
    }
}
