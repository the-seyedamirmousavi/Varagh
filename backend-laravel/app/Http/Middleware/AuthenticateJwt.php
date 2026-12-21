<?php

namespace App\Http\Middleware;

use App\Services\Security\JwtService;
use App\Support\ApiException;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Bearer-token authentication. "jwt" requires a valid token; "jwt:optional" lets anonymous callers
 * through but still rejects a token that is present and bad (the app then refreshes and retries); "jwt:lenient"
 * (the store's lists) treats a bad or expired token like no token at all; "jwt:upload" (routes that receive a whole
 * file in one request) also accepts a token that expired up to [UPLOAD_GRACE_SECONDS] ago: PHP only runs once the last
 * byte has arrived, and a 40 MB recording over a slow mobile line can take longer than the token's 15 minutes. Without
 * it the finished upload is refused, the app renews its token and sends the whole file again, and again.
 */
class AuthenticateJwt
{
    public function __construct(private readonly JwtService $jwt)
    {
    }

    public const UPLOAD_GRACE_SECONDS = 3600;

    public function handle(Request $request, Closure $next, string $mode = 'required'): Response
    {
        $header = (string) $request->header('Authorization', '');
        $hasBearer = stripos($header, 'bearer ') === 0;

        if (! $hasBearer) {
            if (($mode === 'optional' && $header === '') || $mode === 'lenient') {
                return $next($request);
            }
            throw ApiException::unauthorized('UNAUTHORIZED', 'Missing, invalid or expired credentials');
        }
        $claims = $this->jwt->verify(trim(substr($header, 7)), $mode === 'upload' ? self::UPLOAD_GRACE_SECONDS : 30);
        if ($claims === null) {
            // Browsing the store never needs an account: an expired token there is ignored rather than turned away,
            // so a reader whose session could not be renewed still sees the books (the app renews it on its next call).
            if ($mode === 'lenient') {
                return $next($request);
            }
            // Its own code (same status and message): the app renews its 15-minute token and retries, which is routine,
            // so the request log can tell these apart from real failures.
            throw ApiException::unauthorized('TOKEN_EXPIRED', 'Missing, invalid or expired credentials');
        }
        $account = \App\Models\User::find($claims['sub']);
        if (! $account) {
            throw ApiException::unauthorized('UNAUTHORIZED', 'Account unavailable');
        }
        $account->assertAccountEnabled();
        $request->attributes->set('auth_user_id', $claims['sub']);
        $request->attributes->set('auth_roles', $claims['roles']);

        return $next($request);
    }
}
