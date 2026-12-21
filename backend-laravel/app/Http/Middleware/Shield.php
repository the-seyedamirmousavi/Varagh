<?php

namespace App\Http\Middleware;

use App\Services\Security\ShieldService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The first thing every request meets: a client that is banned, or sends more than its share, is turned away here
 * with a tiny 429, before sessions, the database or any controller cost anything. The per-endpoint limits (sign-in,
 * payments, MCP) still apply behind it. A flood from very many addresses needs a CDN in front; this cannot stop it.
 */
class Shield
{
    public function __construct(private readonly ShieldService $shield)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        if (! $this->shield->enabled() || $request->is('up')) {
            return $next($request);
        }
        $retry = $this->shield->admit($request->ip() ?? '0.0.0.0');
        if ($retry !== null) {
            return $this->refuse($request, $retry);
        }

        return $next($request);
    }

    private function refuse(Request $request, int $retryAfter): Response
    {
        $headers = ['Retry-After' => (string) $retryAfter, 'Cache-Control' => 'no-store'];
        if ($request->is('v1/*') || $request->expectsJson()) {
            return response()->json(['code' => 'TOO_MANY_REQUESTS', 'message' => 'Too many requests; try again later'], 429, $headers);
        }

        return response('درخواست‌های زیادی از این نشانی رسید؛ کمی بعد دوباره امتحان کنید.', 429, $headers + ['Content-Type' => 'text/plain; charset=UTF-8']);
    }
}
