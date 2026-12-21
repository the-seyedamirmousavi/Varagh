<?php

namespace App\Http\Middleware;

use App\Services\Diagnostics\ApiLog;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Every /v1 request goes into the API log (the panel's «لاگ درخواست‌ها»), including the ones turned away before a
 * controller (flood shield, validation). The row is written after the answer has gone out.
 */
class LogApiRequests
{
    public function handle(Request $request, Closure $next): Response
    {
        $request->attributes->set('api_log_started', microtime(true));

        return $next($request);
    }

    public function terminate(Request $request, Response $response): void
    {
        if ($request->is('v1/*', 'admin/gutenberg/step')) {
            ApiLog::record($request, $response, (float) $request->attributes->get('api_log_started', microtime(true)));
        }
    }
}
