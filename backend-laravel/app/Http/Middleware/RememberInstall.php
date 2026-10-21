<?php

namespace App\Http\Middleware;

use App\Support\CurrentInstall;
use Carbon\Carbon;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * The first time an installation shows up (header X-Install-Id), it is written down with its time. That moment
 * is what "the first 100 installs" discounts count, even if the app's usage report has not arrived yet.
 */
class RememberInstall
{
    public function handle(Request $request, Closure $next): Response
    {
        if (($id = CurrentInstall::id()) !== null) {
            $now = Carbon::now('UTC')->format('Y-m-d H:i:s.u');
            DB::table('analytics_installs')->insertOrIgnore(['install_id' => $id, 'first_seen_at' => $now, 'last_seen_at' => $now, 'open_count' => 0]);
        }

        return $next($request);
    }
}
