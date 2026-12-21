<?php
namespace App\Http\Middleware;

class DirectDownloadLabels
{
    public function handle($request, $next)
    {
        $response = $next($request);
        if ($request->routeIs('site.*') && str_contains((string)$response->headers->get('Content-Type'), 'text/html')) {
            $response->setContent(strtr($response->getContent(), [
                'دریافت از کافه‌بازار' => 'دانلود مستقیم APK',
                'ورق در کافه‌بازار' => 'دانلود مستقیم ورق',
                'دکمهٔ کافه‌بازار' => 'دکمهٔ دانلود مستقیم',
                'از کافه‌بازار' => 'مستقیم',
            ]));
        }
        return $response;
    }
}
