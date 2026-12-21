<?php

namespace App\Services\Security;

use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/** Issues and validates short-lived HS256 access tokens. Refresh tokens are opaque (see AuthService). */
class JwtService
{
    public const MIN_SECRET_BYTES = 32;

    private string $secret;

    public function __construct()
    {
        $this->secret = self::resolveSecret((string) config('varagh.jwt.secret'), app()->environment('production'));
    }

    public static function resolveSecret(string $configured, bool $production): string
    {
        if (trim($configured) === '') {
            if ($production) {
                throw new RuntimeException('VARAGH_JWT_SECRET must be set in production');
            }

            // Development/test: a stable key derived from APP_KEY (each request is its own process under
            // `php artisan serve`, so a random per-process key would invalidate every token immediately).
            return hash('sha256', 'varagh-jwt|'.config('app.key'));
        }
        if (strlen($configured) < self::MIN_SECRET_BYTES) {
            throw new RuntimeException('VARAGH_JWT_SECRET must be at least '.self::MIN_SECRET_BYTES.' bytes');
        }

        return $configured;
    }

    /** @param  list<string>  $roles */
    public function issueAccessToken(string $userId, array $roles): string
    {
        $now = time();
        sort($roles);

        return JWT::encode([
            'iss' => config('varagh.jwt.issuer'),
            'sub' => $userId,
            'iat' => $now,
            'exp' => $now + $this->accessTtlSeconds(),
            'jti' => (string) Str::uuid(),
            'roles' => array_values($roles),
        ], $this->secret, 'HS256');
    }

    /**
     * @return array{sub: string, roles: list<string>}|null null for anything that is not a valid, unexpired
     *                                                      token issued by this server
     */
    public function verify(string $token, int $leewaySeconds = 30): ?array
    {
        try {
            JWT::$leeway = max(0, $leewaySeconds);
            $claims = (array) JWT::decode($token, new Key($this->secret, 'HS256'));
        } catch (Throwable) {
            return null;
        }
        if (($claims['iss'] ?? null) !== config('varagh.jwt.issuer') || ! is_string($claims['sub'] ?? null)
            || ! Str::isUuid($claims['sub'])) {
            return null;
        }

        return ['sub' => strtolower($claims['sub']), 'roles' => array_map('strval', (array) ($claims['roles'] ?? []))];
    }

    public function accessTtlSeconds(): int
    {
        return (int) config('varagh.jwt.access_ttl_seconds');
    }
}
