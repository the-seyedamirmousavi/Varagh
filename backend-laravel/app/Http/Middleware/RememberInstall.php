<?php

namespace App\Http\Middleware;

use App\Services\Commerce\PremiumGiftService;
use App\Support\CurrentInstall;
use Carbon\Carbon;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * The first time an installation shows up (header X-Install-Id), it is written down with its time. That moment
 * is what "the first 100 installs" discounts and welcome gifts count, even if the app's usage report has not arrived
 * yet; a new installation is offered the welcome gift right then, before its request is answered.
 */
class RememberInstall
{
    public function handle(Request $request, Closure $next): Response
    {
        if (($id = CurrentInstall::id()) !== null) {
            $now = Carbon::now('UTC')->format('Y-m-d H:i:s.u');
            $new = DB::table('analytics_installs')->insertOrIgnore(['install_id' => $id, 'first_seen_at' => $now, 'last_seen_at' => $now, 'open_count' => 0]);
            if ($new > 0) {
                app(PremiumGiftService::class)->onNewInstall($id, Carbon::parse($now, 'UTC'));
            }
        }

        return $next($request);
    }
}
