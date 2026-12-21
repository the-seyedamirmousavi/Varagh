<?php

namespace App\Http\Middleware;

use App\Services\Developer\StudioTokenService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A VaraghStudio token made in the admin panel (see StudioTokenService): "Authorization: Bearer vst_...". Only in
 * the header, never in the address, so it does not end up in access logs. Every other credential (a developer token,
 * a reader's or an admin's access token) is turned away here.
 */
class StudioTokenAuth
{
    public function __construct(private readonly StudioTokenService $tokens)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        $header = (string) $request->header('Authorization', '');
        $token = str_starts_with($header, 'Bearer ') ? trim(substr($header, 7)) : '';
        $studio = $token !== '' ? $this->tokens->authenticate($token) : null;
        if ($studio === null) {
            return response()->json(['message' => 'A valid studio token is required (admin panel > Developer > Studio token): Authorization: Bearer <token>.', 'code' => 'UNAUTHORIZED'], 401,
                ['WWW-Authenticate' => 'Bearer realm="varagh-studio"']);
        }
        // The owner is who the services record in the audit log; no roles are set, so nothing else opens with it.
        $request->attributes->set('auth_user_id', $studio->user_id);
        $request->attributes->set('studio_token', $studio);

        return $next($request);
    }
}
