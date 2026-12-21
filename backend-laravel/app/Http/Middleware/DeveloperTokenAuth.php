<?php

namespace App\Http\Middleware;

use App\Services\Developer\DeveloperTokenService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A developer token made in the admin panel (see DeveloperTokenService): "Authorization: Bearer vrg_...", or
 * ?token=vrg_... in the address for clients that take only a URL (a claude.ai custom connector).
 */
class DeveloperTokenAuth
{
    public function __construct(private readonly DeveloperTokenService $tokens)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        $header = (string) $request->header('Authorization', '');
        $token = str_starts_with($header, 'Bearer ') ? trim(substr($header, 7)) : trim((string) $request->query('token', ''));
        $user = $token !== '' ? $this->tokens->authenticate($token, $credential) : null;
        if ($user === null) {
            return response()->json(['message' => 'A valid developer token is required (admin panel > Developer): Authorization: Bearer <token>, or ?token=<token> in the URL.', 'code' => 'UNAUTHORIZED'], 401,
                ['WWW-Authenticate' => 'Bearer realm="varagh-mcp"']);
        }
        $request->attributes->set('auth_user_id', $user->id);
        $request->attributes->set('auth_roles', $user->roleList());

        $request->attributes->set('studio_ui', $credential->studio_ui === 'full' ? 'full' : 'normal');
        $request->attributes->set('developer_token_id', $credential->id);

        return $next($request);
    }
}
