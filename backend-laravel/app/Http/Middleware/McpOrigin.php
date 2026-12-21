<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Which web pages may talk to the MCP endpoint. Claude Code sends no Origin; claude.ai and Claude Desktop send
 * https://claude.ai. A page of any other site is refused, so it cannot drive the store with a token it got hold of
 * through someone's browser. The list is config varagh.mcp.origins (env VARAGH_MCP_ORIGINS adds hosts, "*" allows all).
 * Also answers the browser's CORS preflight, before the token is checked.
 */
class McpOrigin
{
    private const ALLOW_HEADERS = 'Authorization, Content-Type, Accept, Mcp-Session-Id, Mcp-Protocol-Version, Last-Event-ID';

    public function handle(Request $request, Closure $next): Response
    {
        $origin = (string) $request->header('Origin', '');
        if ($origin !== '' && ! self::allowed($origin, $request->getHost())) {
            return response()->json(['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => -32600, 'message' => 'Origin not allowed: '.$origin]], 403);
        }
        $response = $request->isMethod('OPTIONS') ? response('', 204) : $next($request);
        if ($origin !== '') {
            $response->headers->set('Access-Control-Allow-Origin', $origin);
            $response->headers->set('Vary', 'Origin');
            $response->headers->set('Access-Control-Allow-Methods', 'POST, GET, DELETE, OPTIONS');
            $response->headers->set('Access-Control-Allow-Headers', self::ALLOW_HEADERS);
            $response->headers->set('Access-Control-Expose-Headers', 'Mcp-Session-Id, WWW-Authenticate');
            $response->headers->set('Access-Control-Max-Age', '600');
        }

        return $response;
    }

    public static function allowed(string $origin, string $ownHost): bool
    {
        $host = strtolower((string) parse_url($origin, PHP_URL_HOST));
        if ($host === '') {
            return false;
        }
        if ($host === strtolower($ownHost)) {
            return true;
        }
        foreach ((array) config('varagh.mcp.origins', []) as $pattern) {
            $pattern = strtolower(trim((string) $pattern));
            if ($pattern === '*' || $pattern === $host
                || (str_starts_with($pattern, '*.') && str_ends_with($host, substr($pattern, 1)))) {
                return true;
            }
        }

        return false;
    }
}
