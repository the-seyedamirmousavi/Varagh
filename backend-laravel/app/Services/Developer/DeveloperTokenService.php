<?php

namespace App\Services\Developer;

use App\Models\DeveloperToken;
use App\Models\User;
use App\Services\AuditService;
use App\Support\ApiException;
use Carbon\Carbon;
use Illuminate\Support\Str;

/**
 * Personal access tokens for the developer's tools (the MCP server used from Claude Code). Only an administrator
 * can make one, the token is shown once and stored as a SHA-256 hash, and it stops working when it is revoked,
 * expires, or its owner stops being an enabled administrator.
 */
class DeveloperTokenService
{
    public const PREFIX = 'vrg_';

    public function __construct(private readonly AuditService $audit)
    {
    }

    /** @return array{token: string, model: DeveloperToken} the token in clear text, the only time it exists */
    public function create(string $adminId, string $name, ?int $days, string $studioUi = 'full'): array
    {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 100) {
            throw ApiException::invalid('INVALID_NAME', 'یک نام کوتاه برای توکن بنویسید (مثلاً «لپ‌تاپ من»).');
        }
        if ($days !== null && ($days < 1 || $days > 3650)) {
            throw ApiException::invalid('INVALID_EXPIRY', 'مدت اعتبار باید بین ۱ تا ۳۶۵۰ روز باشد.');
        }
        $plain = self::PREFIX.Str::random(40);
        $now = Carbon::now();
        $model = DeveloperToken::create([
            'user_id' => $adminId, 'name' => $name, 'studio_ui' => $studioUi, 'token_hash' => hash('sha256', $plain), 'prefix' => substr($plain, 0, 10),
            'created_at' => $now, 'expires_at' => $days === null ? null : $now->copy()->addDays($days),
        ]);
        $this->audit->admin($adminId, 'DEVELOPER_TOKEN_CREATED', 'DeveloperToken', $model->id, $name);

        return ['token' => $plain, 'model' => $model];
    }

    public function setStudioUi(string $adminId, string $id, string $studioUi): void
    {
        $token = (Str::isUuid($id) ? DeveloperToken::find($id) : null)
            ?? throw ApiException::notFound('TOKEN_NOT_FOUND', 'توکن پیدا نشد.');
        if ($token->studio_ui !== $studioUi) {
            $token->studio_ui = $studioUi;
            $token->save();
            $this->audit->admin($adminId, 'STUDIO_UI_CHANGED', 'DeveloperToken', $id, $studioUi);
        }
    }

    public function revoke(string $adminId, string $id): void
    {
        $t = (Str::isUuid($id) ? DeveloperToken::find($id) : null) ?? throw ApiException::notFound('TOKEN_NOT_FOUND', 'توکن پیدا نشد.');
        if ($t->revoked_at === null) {
            $t->revoked_at = Carbon::now();
            $t->save();
            $this->audit->admin($adminId, 'DEVELOPER_TOKEN_REVOKED', 'DeveloperToken', $t->id, $t->name);
        }
    }

    /** @return list<array> every token (none of them readable again), newest first */
    public function list(): array
    {
        $owners = User::whereIn('id', DeveloperToken::pluck('user_id'))->pluck('email', 'id');

        return DeveloperToken::orderByDesc('created_at')->get()->map(fn (DeveloperToken $t) => [
            'id' => $t->id, 'name' => $t->name, 'studioUi' => $t->studio_ui, 'prefix' => $t->prefix, 'owner' => $owners[$t->user_id] ?? null,
            'createdAt' => $t->created_at, 'expiresAt' => $t->expires_at, 'lastUsedAt' => $t->last_used_at, 'revokedAt' => $t->revoked_at,
            'state' => $t->revoked_at !== null ? 'REVOKED' : ($t->expires_at !== null && $t->expires_at->isPast() ? 'EXPIRED' : 'ACTIVE'),
        ])->all();
    }

    /** The administrator behind a token, or null when the token is unknown, revoked, expired or its owner lost the role. */
    public function authenticate(string $plain, ?DeveloperToken &$credential = null): ?User
    {
        if (! str_starts_with($plain, self::PREFIX)) {
            return null;
        }
        $t = DeveloperToken::where('token_hash', hash('sha256', $plain))->first();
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

        $credential = $t;
        return $user;
    }
}
