<?php

namespace App\Http\Middleware;

use App\Services\Security\JwtService;
use App\Support\ApiException;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Bearer-token authentication. "jwt" requires a valid token; "jwt:optional" lets anonymous callers
 * through but still rejects a token that is present and bad (the app then refreshes and retries).
 */
class AuthenticateJwt
{
    public function __construct(private readonly JwtService $jwt)
    {
    }

    public function handle(Request $request, Closure $next, string $mode = 'required'): Response
    {
        $header = (string) $request->header('Authorization', '');
        $hasBearer = stripos($header, 'bearer ') === 0;

        if (! $hasBearer) {
            if ($mode === 'optional' && $header === '') {
                return $next($request);
            }
            throw ApiException::unauthorized('UNAUTHORIZED', 'Missing, invalid or expired credentials');
        }
        $claims = $this->jwt->verify(trim(substr($header, 7)));
        if ($claims === null) {
            throw ApiException::unauthorized('UNAUTHORIZED', 'Missing, invalid or expired credentials');
        }
        $request->attributes->set('auth_user_id', $claims['sub']);
        $request->attributes->set('auth_roles', $claims['roles']);

        return $next($request);
    }
}
