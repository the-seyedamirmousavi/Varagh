<?php

namespace App\Services\Identity;

use App\Models\RefreshToken;
use App\Models\User;
use App\Services\AuditService;
use App\Services\Security\JwtService;
use App\Services\Security\PasswordService;
use App\Support\ApiException;
use Carbon\Carbon;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class AuthService
{
    public function __construct(
        private readonly PasswordService $passwords,
        private readonly JwtService $jwt,
        private readonly UserService $userService,
        private readonly AuditService $audit,
    ) {
    }

    /** @return array{accessToken: string, refreshToken: string, expiresIn: int, user: array} */
    public function register(string $username, string $email, string $password, ?string $userAgent): array
    {
        $this->requirePasswordLogin();
        $email = trim($email);
        if (UserLookup::emailExists($email)) {
            throw ApiException::conflict('EMAIL_TAKEN', 'This e-mail is already registered');
        }
        if (UserLookup::usernameExists($username)) {
            throw ApiException::conflict('USERNAME_TAKEN', 'This username is taken');
        }
        try {
            return DB::transaction(function () use ($username, $email, $password, $userAgent) {
                $now = Carbon::now();
                $user = User::create([
                    'email' => $email,
                    'username' => $username,
                    'password_hash' => $this->passwords->hash($password),
                    'roles' => 'USER',
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                $user->refresh(); // pick up the column defaults (enabled, bio, ...)
                $this->audit->user($user->id, 'USER_REGISTERED', 'User', $user->id);

                return $this->issue($user, (string) Str::uuid(), $userAgent);
            });
        } catch (UniqueConstraintViolationException) { // lost a race with a concurrent registration
            throw ApiException::conflict('USERNAME_TAKEN', 'This username or e-mail is already registered');
        }
    }

    public function login(string $email, string $password, ?string $userAgent): array
    {
        $this->requirePasswordLogin();
        $user = UserLookup::byEmail($email);
        $matches = $this->passwords->matches($password, $user?->password_hash);
        if ($user === null || ! $matches) {
            throw ApiException::unauthorized('INVALID_CREDENTIALS', 'E-mail or password is incorrect');
        }

        $user->assertAccountEnabled();
        return DB::transaction(function () use ($user, $userAgent) {
            $this->audit->user($user->id, 'USER_LOGIN', 'User', $user->id);

            return $this->issue($user, (string) Str::uuid(), $userAgent);
        });
    }

    /**
     * Rotates a refresh token. A token that was already used is treated as stolen: its whole family is
     * revoked. The revocation is committed before the request fails.
     *
     * @return array{accessToken: string, refreshToken: string, expiresIn: int}
     */
    public function refresh(string $token, ?string $userAgent): array
    {
        $result = DB::transaction(function () use ($token, $userAgent) {
            $now = Carbon::now();
            $stored = RefreshToken::where('token_hash', hash('sha256', $token))->lockForUpdate()->first();
            if ($stored && $stored->expires_at->isAfter($now)) {
                User::find($stored->user_id)?->assertAccountEnabled();
            }
            if ($stored === null || $stored->revoked_at !== null || ! $stored->expires_at->isAfter($now)) {
                return 'invalid';
            }
            if ($stored->used_at !== null) {
                RefreshToken::where('family_id', $stored->family_id)->whereNull('revoked_at')->update(['revoked_at' => $now]);
                $this->audit->user($stored->user_id, 'REFRESH_TOKEN_REUSE', 'User', $stored->user_id);

                return 'invalid';
            }
            $user = User::find($stored->user_id);
            if ($user === null || ! $user->enabled) {
                return 'invalid';
            }
            $stored->used_at = $now;
            $stored->save();
            $issued = $this->issue($user, $stored->family_id, $userAgent);

            return ['accessToken' => $issued['accessToken'], 'refreshToken' => $issued['refreshToken'], 'expiresIn' => $issued['expiresIn']];
        });
        if ($result === 'invalid') {
            throw ApiException::unauthorized('INVALID_REFRESH_TOKEN', 'Session expired');
        }

        return $result;
    }

    /** Revokes the session the token belongs to. Idempotent and silent for unknown tokens. */
    public function logout(string $token): void
    {
        DB::transaction(function () use ($token) {
            $stored = RefreshToken::where('token_hash', hash('sha256', $token))->lockForUpdate()->first();
            if ($stored !== null) {
                RefreshToken::where('family_id', $stored->family_id)->whereNull('revoked_at')->update(['revoked_at' => Carbon::now()]);
                $this->audit->user($stored->user_id, 'USER_LOGOUT', 'User', $stored->user_id);
            }
        });
    }

    public function logoutEverywhere(string $userId): void
    {
        DB::transaction(function () use ($userId) {
            RefreshToken::where('user_id', $userId)->whereNull('revoked_at')->update(['revoked_at' => Carbon::now()]);
            $this->audit->user($userId, 'USER_LOGOUT_ALL', 'User', $userId);
        });
    }

    /** A fresh session (new refresh-token family) for an account that was just authenticated by some method. */
    public function issueFor(User $user, ?string $userAgent): array
    {
        return DB::transaction(fn () => $this->issue($user, (string) Str::uuid(), $userAgent));
    }

    /** Expired sessions older than a day are purged nightly. */
    public function purgeExpiredSessions(): int
    {
        return RefreshToken::where('expires_at', '<', Carbon::now()->subDay())->delete();
    }

    private function requirePasswordLogin(): void
    {
        if (! config('varagh.auth.password_login_enabled')) {
            throw ApiException::notFound('LOGIN_METHOD_DISABLED', 'Sign-in with a password is not available');
        }
    }

    private function issue(User $user, string $familyId, ?string $userAgent): array
    {
        $now = Carbon::now();
        $refreshValue = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        RefreshToken::create([
            'user_id' => $user->id,
            'family_id' => $familyId,
            'token_hash' => hash('sha256', $refreshValue),
            'issued_at' => $now,
            'expires_at' => $now->copy()->addSeconds((int) config('varagh.jwt.refresh_ttl_seconds')),
            'user_agent' => $userAgent === null ? null : mb_substr($userAgent, 0, 200),
        ]);

        return [
            'accessToken' => $this->jwt->issueAccessToken($user->id, $user->roleList()),
            'refreshToken' => $refreshValue,
            'expiresIn' => $this->jwt->accessTtlSeconds(),
            'user' => $this->userService->toProfile($user),
        ];
    }
}
