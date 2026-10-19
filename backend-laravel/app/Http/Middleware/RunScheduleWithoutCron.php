<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * A scheduler for hosts without cron: after a response has been sent, once a minute at most, the due scheduled
 * commands run (see routes/console.php). With a real cron entry (`php artisan schedule:run` every minute) this is
 * harmless; VARAGH_INTERNAL_CRON=false turns it off. Needs a quiet traffic of at least one request a minute to be
 * punctual, and nothing important depends on exact timing (orders expire a minute later, at worst).
 */
class RunScheduleWithoutCron
{
    public function handle(Request $request, Closure $next): Response
    {
        return $next($request);
    }

    public function terminate(Request $request, Response $response): void
    {
        if (! config('varagh.internal_cron') || app()->environment('testing') || app()->runningInConsole()) {
            return;
        }
        $marker = storage_path('framework/schedule.last');
        if (is_file($marker) && time() - (int) @filemtime($marker) < 60) {
            return;
        }
        @touch($marker); // claimed first, so concurrent requests do not all run it
        try {
            Artisan::call('schedule:run');
        } catch (Throwable $e) {
            Log::warning('Built-in scheduler failed: '.$e->getMessage());
        }
    }
}
