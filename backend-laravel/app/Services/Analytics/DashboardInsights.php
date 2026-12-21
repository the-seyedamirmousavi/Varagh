<?php

namespace App\Services\Analytics;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The dashboard's trend numbers for a period, each against the period just before it: is the app growing, do readers
 * stay, where do they drop off on the way from opening the app to reading a book, and when are they around.
 */
final class DashboardInsights
{
    private const FORMAT = 'Y-m-d H:i:s.u';

    public function report(int $days): array
    {
        $now = Carbon::now('UTC');
        $from = $now->copy()->subDays($days);
        $prevFrom = $from->copy()->subDays($days);

        return [
            'days' => $days,
            'kpis' => $this->kpis($prevFrom, $from, $now),
            'stickiness' => $this->stickiness($now),
            'funnel' => $this->funnel($from, $now),
            'cohorts' => $this->cohorts($now),
            'hours' => $this->hours($from, $now),
            'topDownloads' => $this->topDownloads($from, $now),
            'daily' => $this->daily($from, $now),
        ];
    }

    /** Each number for this period and the one before it. */
    private function kpis(Carbon $prevFrom, Carbon $from, Carbon $to): array
    {
        $measure = function (Carbon $a, Carbon $b): array {
            $fa = $a->format(self::FORMAT);
            $fb = $b->format(self::FORMAT);
            $events = fn () => DB::table('analytics_events')->where('received_at', '>=', $fa)->where('received_at', '<', $fb);
            $tz = AnalyticsReading::timezone();
            $da = $a->copy()->setTimezone($tz)->toDateString();
            $db = $b->copy()->setTimezone($tz)->toDateString();
            $reading = DB::table('analytics_reading_days')->where('day', '>=', $da)->where('day', '<', $db);

            return [
                'newInstalls' => DB::table('analytics_installs')->where('first_seen_at', '>=', $fa)->where('first_seen_at', '<', $fb)->count(),
                'activeInstalls' => (int) $events()->distinct()->count('install_id'),
                'readingMinutes' => intdiv((int) (clone $reading)->sum('seconds'), 60),
                'readers' => (int) (clone $reading)->where('seconds', '>=', 60)->distinct()->count('install_id'),
                'downloads' => $events()->where('name', 'store_download')->count(),
                'booksOpened' => $events()->where('name', 'book_opened')->count(),
                'newAccounts' => DB::table('users')->where('created_at', '>=', $fa)->where('created_at', '<', $fb)->count(),
                'errors' => $events()->whereIn('name', ['app_error', 'app_crash'])->count(),
                'rating' => ($r = DB::table('feedback')->where('created_at', '>=', $fa)->where('created_at', '<', $fb)->whereNotNull('rating')->avg('rating')) === null ? null : round((float) $r, 2),
            ];
        };
        $now = $measure($from, $to);
        $before = $measure($prevFrom, $from);
        $out = [];
        foreach ($now as $key => $value) {
            $prev = $before[$key];
            $out[$key] = ['value' => $value, 'previous' => $prev,
                'change' => $value === null || $prev === null || (float) $prev === 0.0 ? null : (int) round(($value - $prev) / $prev * 100)];
        }
        // minutes per reader: how deep reading goes, not only how many read
        $per = fn ($m, $r) => $r ? round($m / $r, 1) : null;
        $out['minutesPerReader'] = ['value' => $per($now['readingMinutes'], $now['readers']), 'previous' => $per($before['readingMinutes'], $before['readers']), 'change' => null];
        if ($out['minutesPerReader']['value'] !== null && $out['minutesPerReader']['previous']) {
            $out['minutesPerReader']['change'] = (int) round(($out['minutesPerReader']['value'] - $out['minutesPerReader']['previous']) / $out['minutesPerReader']['previous'] * 100);
        }

        return $out;
    }

    /** Daily actives over 30-day actives: how much of the audience comes back every day. */
    private function stickiness(Carbon $now): array
    {
        $since = $now->copy()->subDays(30)->format(self::FORMAT);
        $mau = (int) DB::table('analytics_events')->where('received_at', '>=', $since)->distinct()->count('install_id');
        $wau = (int) DB::table('analytics_events')->where('received_at', '>=', $now->copy()->subDays(7)->format(self::FORMAT))->distinct()->count('install_id');
        $perDay = DB::table('analytics_events')->where('received_at', '>=', $since)->groupByRaw(\App\Support\Sql::day('received_at'))
            ->selectRaw('count(distinct install_id) as n')->pluck('n')->map(fn ($n) => (int) $n);
        $dau = $perDay->isEmpty() ? 0 : round($perDay->sum() / 30, 1);

        return ['dau' => $dau, 'wau' => $wau, 'mau' => $mau, 'dauMau' => $mau ? round($dau / $mau * 100) : null, 'wauMau' => $mau ? round($wau / $mau * 100) : null];
    }

    /** From opening the app to reading: how many phones reached each step in the period. */
    private function funnel(Carbon $from, Carbon $to): array
    {
        $fa = $from->format(self::FORMAT);
        $fb = $to->format(self::FORMAT);
        $q = fn () => DB::table('analytics_events')->where('received_at', '>=', $fa)->where('received_at', '<', $fb);
        $steps = [
            ['key' => 'opened', 'label' => 'اپ را باز کردند', 'n' => (int) $q()->distinct()->count('install_id')],
            ['key' => 'store', 'label' => 'به فروشگاه رفتند', 'n' => (int) $q()->where('name', 'screen_view')->where('screen', 'store')->distinct()->count('install_id')],
            ['key' => 'book', 'label' => 'صفحهٔ کتابی را دیدند', 'n' => (int) $q()->where('name', 'store_book_view')->distinct()->count('install_id')],
            ['key' => 'download', 'label' => 'کتابی دانلود کردند', 'n' => (int) $q()->where('name', 'store_download')->distinct()->count('install_id')],
            ['key' => 'open', 'label' => 'کتابی باز کردند', 'n' => (int) $q()->where('name', 'book_opened')->distinct()->count('install_id')],
            ['key' => 'read', 'label' => 'دست‌کم یک جلسه خواندند', 'n' => (int) $q()->where('name', 'reading_session')->distinct()->count('install_id')],
        ];
        $top = max(1, $steps[0]['n']);
        foreach ($steps as $i => &$s) {
            $s['ofAll'] = round($s['n'] / $top * 100);
            $s['ofPrevious'] = $i === 0 ? 100 : ($steps[$i - 1]['n'] ? round($s['n'] / $steps[$i - 1]['n'] * 100) : 0);
        }
        unset($s);

        return $steps;
    }

    /**
     * Retention by the week a phone was first seen (the last 8 weeks): of the phones installed that week, how many were
     * still using the app (any usage report) a day, a week and a month later. Null while a week is too young to tell.
     */
    private function cohorts(Carbon $now): array
    {
        $tz = AnalyticsReading::timezone();
        $out = [];
        $weekStart = $now->copy()->setTimezone($tz)->startOfWeek(Carbon::SATURDAY);
        for ($i = 7; $i >= 0; $i--) {
            $start = $weekStart->copy()->subWeeks($i);
            $end = $start->copy()->addWeek();
            $rows = DB::table('analytics_installs')->where('first_seen_at', '>=', $start->copy()->utc()->format(self::FORMAT))
                ->where('first_seen_at', '<', $end->copy()->utc()->format(self::FORMAT))->get(['first_seen_at', 'last_seen_at', 'open_count']);
            $n = $rows->count();
            $kept = function (int $afterDays) use ($rows, $end, $now, $n) {
                if ($n === 0 || $end->copy()->addDays($afterDays)->greaterThan($now)) {
                    return null;
                }
                $k = $rows->filter(fn ($r) => Carbon::parse((string) $r->last_seen_at, 'UTC')->greaterThanOrEqualTo(Carbon::parse((string) $r->first_seen_at, 'UTC')->addDays($afterDays)))->count();

                return round($k / $n * 100);
            };
            $out[] = ['week' => $start->toDateString(), 'installs' => $n,
                'returned' => $n ? round($rows->where('open_count', '>=', 2)->count() / $n * 100) : null,
                'd1' => $kept(1), 'd7' => $kept(7), 'd30' => $kept(30)];
        }

        return $out;
    }

    /** When readers are around: app opens per hour of the day (Tehran time) in the period. */
    private function hours(Carbon $from, Carbon $to): array
    {
        $tz = AnalyticsReading::timezone();
        $hours = array_fill(0, 24, 0);
        foreach (DB::table('analytics_events')->where('name', 'app_open')->where('received_at', '>=', $from->format(self::FORMAT))
            ->where('received_at', '<', $to->format(self::FORMAT))->limit(100000)->pluck('client_time') as $t) {
            $hours[(int) Carbon::parse((string) $t, 'UTC')->setTimezone($tz)->format('G')]++;
        }

        return array_map(fn ($h, $n) => ['label' => sprintf('%02d', $h), 'value' => $n], array_keys($hours), $hours);
    }

    private function topDownloads(Carbon $from, Carbon $to): array
    {
        return DB::table('analytics_events')->where('name', 'store_download')->where('received_at', '>=', $from->format(self::FORMAT))
            ->where('received_at', '<', $to->format(self::FORMAT))->whereNotNull('props->title')
            ->groupBy('props->title')->select('props->title as title')->selectRaw('count(*) as n, count(distinct install_id) as u')
            ->orderByDesc('n')->limit(8)->get()->map(fn ($r) => ['title' => (string) $r->title, 'downloads' => (int) $r->n, 'installs' => (int) $r->u])->all();
    }

    /** Per day of the period: downloads and errors the app reported (the other daily series come from AnalyticsService). */
    private function daily(Carbon $from, Carbon $to): array
    {
        $day = \App\Support\Sql::day('received_at');
        $rows = DB::table('analytics_events')->where('received_at', '>=', $from->format(self::FORMAT))->where('received_at', '<', $to->format(self::FORMAT))
            ->whereIn('name', ['store_download', 'app_error', 'app_crash'])->groupByRaw($day)
            ->selectRaw("{$day} as day, sum(case when name = 'store_download' then 1 else 0 end) as downloads, sum(case when name <> 'store_download' then 1 else 0 end) as errors")
            ->get()->keyBy('day');
        $out = [];
        for ($d = $from->copy()->startOfDay(); $d->lessThanOrEqualTo($to); $d->addDay()) {
            $k = $d->toDateString();
            $out[] = ['day' => $k, 'downloads' => (int) ($rows[$k]->downloads ?? 0), 'errors' => (int) ($rows[$k]->errors ?? 0)];
        }

        return $out;
    }
}
