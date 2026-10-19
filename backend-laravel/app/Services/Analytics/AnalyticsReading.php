<?php

namespace App\Services\Analytics;

use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Daily reading time per installation. Every `reading_session` event the app sends (seconds read, pages, and when
 * it started) is added to the row of its device and day; a session that runs past midnight is split between the
 * days, so "minutes read on Saturday" is exact. Days are calendar days in the analytics time zone
 * (VARAGH_ANALYTICS_TIMEZONE, default Asia/Tehran).
 */
final class AnalyticsReading
{
    private const MAX_SESSION_SECONDS = 12 * 3600;

    private const FORMAT = 'Y-m-d H:i:s.u';

    public static function timezone(): string
    {
        return (string) config('varagh.analytics.timezone', 'Asia/Tehran');
    }

    /** Adds one reading session that ended at [$endedAt] to its device's daily totals. */
    public static function record(string $installId, CarbonInterface $endedAt, array $props): void
    {
        $seconds = (int) ($props['seconds'] ?? 0);
        if ($seconds < 1) {
            return;
        }
        $seconds = min($seconds, self::MAX_SESSION_SECONDS);
        $pages = max((int) ($props['pages_read'] ?? 0), 0);
        $end = Carbon::instance($endedAt)->setTimezone(self::timezone());
        $start = $end->copy()->subSeconds($seconds);
        // The app also sends exact start/end times; believe them when they agree with the length.
        if (isset($props['started_at'], $props['ended_at']) && is_numeric($props['started_at']) && is_numeric($props['ended_at'])) {
            $s = Carbon::createFromTimestampMs((int) $props['started_at'], self::timezone());
            $e = Carbon::createFromTimestampMs((int) $props['ended_at'], self::timezone());
            if ($e->greaterThan($s) && abs($e->diffInSeconds($s, true) - $seconds) <= 5 && $e->lessThanOrEqualTo(Carbon::now()->addMinutes(5))) {
                [$start, $end] = [$s, $e];
            }
        }

        // Cut the session at every local midnight.
        $segments = [];
        for ($cursor = $start->copy(); $cursor->lessThan($end);) {
            $dayEnd = $cursor->copy()->endOfDay()->addSecond()->startOfDay();
            $stop = $dayEnd->lessThan($end) ? $dayEnd : $end;
            $segments[] = [$cursor->format('Y-m-d'), (int) round($stop->diffInSeconds($cursor, true))];
            $cursor = $stop->copy();
        }
        if ($segments === []) {
            $segments = [[$end->format('Y-m-d'), $seconds]];
        }
        $total = max(array_sum(array_column($segments, 1)), 1);
        $pagesLeft = $pages;
        $now = Carbon::now('UTC')->format(self::FORMAT);
        foreach ($segments as $i => [$day, $part]) {
            $share = $i === array_key_last($segments) ? $pagesLeft : (int) round($pages * $part / $total);
            $pagesLeft -= $share;
            DB::table('analytics_reading_days')->insertOrIgnore(['install_id' => $installId, 'day' => $day, 'seconds' => 0, 'sessions' => 0, 'pages' => 0, 'updated_at' => $now]);
            DB::table('analytics_reading_days')->where('install_id', $installId)->where('day', $day)->update([
                'seconds' => DB::raw('seconds + '.(int) $part),
                'sessions' => DB::raw('sessions + '.($i === array_key_last($segments) ? 1 : 0)),
                'pages' => DB::raw('pages + '.max($share, 0)),
                'updated_at' => $now,
            ]);
        }
    }

    /**
     * Reading over the last [$days] days, every day listed (zeros included).
     *
     * @return array{days: int, timezone: string, totalSeconds: int, activeReaders: int, perDay: list<array>, perInstall: list<array>}
     */
    public static function report(int $days, ?string $installId = null): array
    {
        $range = min(max($days, 1), 365);
        $tz = self::timezone();
        $today = Carbon::now($tz)->startOfDay();
        $from = $today->copy()->subDays($range - 1)->format('Y-m-d');
        $query = DB::table('analytics_reading_days')->where('day', '>=', $from);
        if ($installId !== null) {
            $query->where('install_id', strtolower($installId));
        }
        $rows = $query->get();

        $byDay = [];
        $byInstall = [];
        foreach ($rows as $r) {
            $d = &$byDay[$r->day];
            $d['seconds'] = ($d['seconds'] ?? 0) + (int) $r->seconds;
            $d['sessions'] = ($d['sessions'] ?? 0) + (int) $r->sessions;
            $d['pages'] = ($d['pages'] ?? 0) + (int) $r->pages;
            $d['readers'] = ($d['readers'] ?? 0) + 1;
            unset($d);
            $i = &$byInstall[$r->install_id];
            $i['seconds'] = ($i['seconds'] ?? 0) + (int) $r->seconds;
            $i['sessions'] = ($i['sessions'] ?? 0) + (int) $r->sessions;
            $i['pages'] = ($i['pages'] ?? 0) + (int) $r->pages;
            $i['days'] = ($i['days'] ?? 0) + 1;
            $i['lastDay'] = max($i['lastDay'] ?? '', $r->day);
            unset($i);
        }

        $perDay = [];
        for ($d = $today->copy()->subDays($range - 1); $d->lessThanOrEqualTo($today); $d->addDay()) {
            $key = $d->format('Y-m-d');
            $x = $byDay[$key] ?? [];
            $perDay[] = ['day' => $key, 'seconds' => $x['seconds'] ?? 0, 'minutes' => (int) round(($x['seconds'] ?? 0) / 60), 'sessions' => $x['sessions'] ?? 0,
                'pages' => $x['pages'] ?? 0, 'readers' => $x['readers'] ?? 0];
        }

        $devices = DB::table('analytics_installs')->whereIn('install_id', array_keys($byInstall))->get()->keyBy('install_id');
        $perInstall = [];
        foreach ($byInstall as $id => $x) {
            $perInstall[] = [
                'installId' => $id, 'deviceModel' => $devices[$id]->device_model ?? null, 'seconds' => $x['seconds'], 'minutes' => (int) round($x['seconds'] / 60),
                'activeDays' => $x['days'], 'avgMinutesPerActiveDay' => round($x['seconds'] / 60 / max($x['days'], 1), 1),
                'sessions' => $x['sessions'], 'pages' => $x['pages'], 'lastDay' => $x['lastDay'],
            ];
        }
        usort($perInstall, fn ($a, $b) => $b['seconds'] <=> $a['seconds']);

        return [
            'days' => $range, 'timezone' => $tz, 'totalSeconds' => array_sum(array_column($perDay, 'seconds')),
            'activeReaders' => count($byInstall), 'perDay' => $perDay, 'perInstall' => $perInstall,
        ];
    }

    /** Streams "install, day, minutes, ..." for a spreadsheet (every device and day on record, oldest first). */
    public static function export(callable $sink): void
    {
        foreach (DB::table('analytics_reading_days as r')->leftJoin('analytics_installs as i', 'i.install_id', '=', 'r.install_id')
            ->orderBy('r.day')->orderBy('r.install_id')->select('r.*', 'i.device_model', 'i.app_version')->cursor() as $row) {
            $sink($row);
        }
    }
}
