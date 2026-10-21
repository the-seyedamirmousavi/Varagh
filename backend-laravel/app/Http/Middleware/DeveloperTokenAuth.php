<?php

namespace App\Http\Middleware;

use App\Services\Developer\DeveloperTokenService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** "Authorization: Bearer vrg_..." with a developer token made in the admin panel (see DeveloperTokenService). */
class DeveloperTokenAuth
{
    public function __construct(private readonly DeveloperTokenService $tokens)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        $header = (string) $request->header('Authorization', '');
        $user = str_starts_with($header, 'Bearer ') ? $this->tokens->authenticate(trim(substr($header, 7))) : null;
        if ($user === null) {
            return response()->json(['message' => 'A valid developer token is required (admin panel > Developer).', 'code' => 'UNAUTHORIZED'], 401,
                ['WWW-Authenticate' => 'Bearer realm="varagh-mcp"']);
        }
        $request->attributes->set('auth_user_id', $user->id);
        $request->attributes->set('auth_roles', $user->roleList());

        return $next($request);
    }
}
