<?php

namespace App\Services\Analytics;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Installs against removals. Android never tells anyone that an app was removed, so it is inferred: from 1.3 on the
 * app checks in once a day in the background (GET /v1/inbox), opened or not. An installation that has checked in at
 * least once and then stays silent for `uninstall_after_days` (default 4) has most likely been removed; its last sign
 * of life is the day it is counted on. Phones whose maker stops background work (some battery savers) can look
 * removed until the app is opened again, and then they come back by themselves. Older versions never check in: for
 * them only "not seen for 30 days" is known, shown apart as "lost".
 */
final class Retention
{
    private const FORMAT = 'Y-m-d H:i:s.u';

    public static function silentDays(): int
    {
        return max(2, (int) config('varagh.analytics.uninstall_after_days', 4));
    }

    /**
     * @return array{
     *   days: int, silentDays: int, installsTotal: int, tracked: int, removed: int, stillInstalled: int, lost: int,
     *   neverReturned: int, removedInRange: int, newInRange: int,
     *   daily: list<array{day: string, installs: int, removals: int, final: bool}>
     * }
     */
    public static function report(int $days = 14): array
    {
        $range = min(max($days, 1), 365);
        $now = Carbon::now('UTC');
        $silent = self::silentDays();
        $cutoff = $now->copy()->subDays($silent);
        $since = $now->copy()->subDays($range)->startOfDay();
        $alive = 'case when last_ping_at is not null and last_ping_at > last_seen_at then last_ping_at else last_seen_at end';

        $total = DB::table('analytics_installs')->count();
        $tracked = DB::table('analytics_installs')->whereNotNull('last_ping_at')->count();
        // the newest sign of life of each tracked installation that has gone silent
        $gone = DB::table('analytics_installs')->whereNotNull('last_ping_at')
            ->whereRaw("({$alive}) < ?", [$cutoff->format(self::FORMAT)])
            ->selectRaw("{$alive} as alive")->pluck('alive');
        $lost = DB::table('analytics_installs')->whereNull('last_ping_at')
            ->where('last_seen_at', '<', $now->copy()->subDays(30)->format(self::FORMAT))->count();
        $neverReturned = DB::table('analytics_installs')->where('open_count', '<=', 1)
            ->where('last_seen_at', '<', $now->copy()->subDays(7)->format(self::FORMAT))->count();

        $removalsByDay = [];
        foreach ($gone as $at) {
            $day = Carbon::parse((string) $at, 'UTC')->toDateString();
            $removalsByDay[$day] = ($removalsByDay[$day] ?? 0) + 1;
        }
        $installsByDay = DB::table('analytics_installs')->where('first_seen_at', '>=', $since->format(self::FORMAT))
            ->selectRaw(\App\Support\Sql::day('first_seen_at').' as day, count(*) as n')->groupByRaw(\App\Support\Sql::day('first_seen_at'))
            ->pluck('n', 'day');

        $daily = [];
        $removedInRange = 0;
        $newInRange = 0;
        for ($d = $since->copy(); $d->lessThanOrEqualTo($now); $d->addDay()) {
            $key = $d->toDateString();
            $removals = (int) ($removalsByDay[$key] ?? 0);
            $installs = (int) ($installsByDay[$key] ?? 0);
            $removedInRange += $removals;
            $newInRange += $installs;
            // the last few days are not settled: a phone that went quiet then is not counted until it has been silent long enough
            $daily[] = ['day' => $key, 'installs' => $installs, 'removals' => $removals, 'final' => $d->copy()->endOfDay()->lessThan($cutoff)];
        }

        return [
            'days' => $range, 'silentDays' => $silent, 'installsTotal' => $total, 'tracked' => $tracked,
            'removed' => $gone->count(), 'stillInstalled' => max(0, $total - $gone->count() - $lost), 'lost' => $lost,
            'neverReturned' => $neverReturned, 'removedInRange' => $removedInRange, 'newInRange' => $newInRange, 'daily' => $daily,
        ];
    }
}
