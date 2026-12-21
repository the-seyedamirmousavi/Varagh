<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

final class SiteHeaders
{
    public function handle(Request $request, Closure $next)
    {
        if (app()->environment('production') && !$request->secure() && $request->isMethod('GET')
            && $request->getHost() === 'varagh.m-id.ir') {
            return redirect()->away('https://varagh.m-id.ir'.$request->getRequestUri(),301);
        }
        $response = $next($request);
        $headers = $response->headers;
        $headers->set('X-Content-Type-Options','nosniff');
        $headers->set('Referrer-Policy','strict-origin-when-cross-origin');
        if (!$request->routeIs('site.sitemap','site.sitemap.part')) {
            $headers->set('Cache-Control','private, no-store');
        }
        if ($request->routeIs('site.*')) {
            $headers->set('Content-Security-Policy',"base-uri 'self'; object-src 'none'; frame-ancestors 'self'; script-src 'self' 'unsafe-inline'; connect-src 'self'");
        }
        return $response;
    }
}
