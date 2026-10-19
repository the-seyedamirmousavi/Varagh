<?php

namespace App\Services\Analytics;

use App\Support\Sql;
use App\Support\ApiException;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The detailed side of usage analytics for the admin: how readers move between screens (how often, in which
 * order, for how long), and everything one installation did, launch by launch. Aggregated in PHP from the
 * raw events so it works the same on SQLite and PostgreSQL; the number of rows read is capped.
 */
class AnalyticsInsights
{
    private const FORMAT = 'Y-m-d H:i:s.u';

    private const ROW_CAP = 300_000;

    /** The screens a bottom-bar tab leads to, in the order readers see them. */
    public const TABS = ['library', 'store', 'history', 'social', 'profile', 'settings'];

    /**
     * @return array{
     *   days: int, screens: list<array>, transitions: list<array>, tabs: list<array>, visitBuckets: array<string, list<array>>,
     *   session: array{foregroundCount: int, avgForegroundSeconds: float, backgroundCount: int, avgBackgroundSeconds: float}
     * }
     */
    public function flow(int $days): array
    {
        $range = min(max($days, 1), 365);
        $since = Carbon::now('UTC')->subDays($range)->format(self::FORMAT);

        $screens = [];
        $transitions = [];
        $perInstall = [];
        $rows = DB::table('analytics_events')->where('received_at', '>=', $since)->where('name', 'screen_view')
            ->whereNotNull('screen')->orderBy('id')->limit(self::ROW_CAP)->get(['install_id', 'screen', 'props']);
        $seconds = [];
        foreach ($rows as $r) {
            $props = $r->props === null ? [] : (json_decode($r->props, true) ?: []);
            $s = $r->screen;
            $screens[$s]['visits'] = ($screens[$s]['visits'] ?? 0) + 1;
            $perInstall[$s][$r->install_id] = ($perInstall[$s][$r->install_id] ?? 0) + 1;
            $from = $props['from'] ?? null;
            if (is_string($from) && $from !== '') {
                $key = $from.'>'.$s;
                $transitions[$key] = ($transitions[$key] ?? 0) + 1;
                if (isset($props['prev_seconds']) && is_numeric($props['prev_seconds'])) {
                    $seconds[$from][] = (float) $props['prev_seconds'];
                }
            }
        }

        $screenRows = [];
        $buckets = [];
        foreach ($screens as $name => $data) {
            $installs = count($perInstall[$name]);
            $times = $seconds[$name] ?? [];
            $screenRows[] = [
                'screen' => $name, 'visits' => $data['visits'], 'installs' => $installs,
                'visitsPerInstall' => round($data['visits'] / max($installs, 1), 2),
                'maxByOneInstall' => max($perInstall[$name]),
                'avgSeconds' => $times === [] ? null : round(array_sum($times) / count($times), 1),
            ];
            $b = ['1' => 0, '2-3' => 0, '4-10' => 0, '11-30' => 0, '31+' => 0];
            foreach ($perInstall[$name] as $n) {
                $b[$n <= 1 ? '1' : ($n <= 3 ? '2-3' : ($n <= 10 ? '4-10' : ($n <= 30 ? '11-30' : '31+')))]++;
            }
            $buckets[$name] = array_map(fn ($label, $count) => ['label' => $label, 'installs' => $count], array_keys($b), $b);
        }
        usort($screenRows, fn ($a, $b) => $b['visits'] <=> $a['visits']);

        $flows = [];
        foreach ($transitions as $key => $count) {
            [$from, $to] = explode('>', $key, 2);
            $flows[] = ['from' => $from, 'to' => $to, 'count' => $count];
        }
        usort($flows, fn ($a, $b) => $b['count'] <=> $a['count']);

        return [
            'days' => $range,
            'screens' => $screenRows,
            'transitions' => array_slice($flows, 0, 40),
            'tabs' => $this->tabs($since),
            'visitBuckets' => $buckets,
            'session' => $this->sessionStats($since),
        ];
    }

    /** How often each bottom-bar tab was tapped (and re-tapped while already open). */
    private function tabs(string $since): array
    {
        $out = [];
        $rows = DB::table('analytics_events')->where('received_at', '>=', $since)->where('name', 'tab_select')
            ->limit(self::ROW_CAP)->get(['install_id', 'props']);
        foreach ($rows as $r) {
            $props = $r->props === null ? [] : (json_decode($r->props, true) ?: []);
            $tab = is_string($props['tab'] ?? null) ? $props['tab'] : null;
            if ($tab === null) {
                continue;
            }
            $out[$tab]['taps'] = ($out[$tab]['taps'] ?? 0) + 1;
            $out[$tab]['reselects'] = ($out[$tab]['reselects'] ?? 0) + (empty($props['reselect']) ? 0 : 1);
            $out[$tab]['installs'][$r->install_id] = true;
        }
        $list = [];
        foreach ($out as $tab => $d) {
            $list[] = ['tab' => $tab, 'taps' => $d['taps'], 'reselects' => $d['reselects'], 'installs' => count($d['installs'])];
        }
        usort($list, fn ($a, $b) => $b['taps'] <=> $a['taps']);

        return $list;
    }

    private function sessionStats(string $since): array
    {
        $fg = [];
        $bg = [];
        $rows = DB::table('analytics_events')->where('received_at', '>=', $since)->whereIn('name', ['app_background', 'app_foreground'])
            ->limit(self::ROW_CAP)->get(['name', 'props']);
        foreach ($rows as $r) {
            $props = $r->props === null ? [] : (json_decode($r->props, true) ?: []);
            if ($r->name === 'app_background' && isset($props['foreground_seconds'])) {
                $fg[] = (float) $props['foreground_seconds'];
            } elseif ($r->name === 'app_foreground' && isset($props['background_seconds'])) {
                $bg[] = (float) $props['background_seconds'];
            }
        }

        return [
            'foregroundCount' => count($fg), 'avgForegroundSeconds' => $fg === [] ? 0.0 : round(array_sum($fg) / count($fg), 1),
            'backgroundCount' => count($bg), 'avgBackgroundSeconds' => $bg === [] ? 0.0 : round(array_sum($bg) / count($bg), 1),
        ];
    }

    /**
     * Installations with their screen visit counts, most recently active first.
     *
     * @return array{items: list<array>, page: int, size: int, total: int, totalPages: int}
     */
    public function installs(?string $q, int $page, int $size): array
    {
        $page = max($page, 0);
        $size = min(max($size, 1), 100);
        $query = DB::table('analytics_installs');
        if ($q !== null && trim($q) !== '') {
            $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], mb_strtolower(trim($q))).'%';
            $query->where(function ($w) use ($like) {
                $w->whereRaw("lower(".Sql::text('install_id').") like ? ".Sql::likeEscape(), [$like])
                    ->orWhereRaw("lower(coalesce(device_model, '')) like ? ".Sql::likeEscape(), [$like])
                    ->orWhereRaw("lower(coalesce(app_version, '')) like ? ".Sql::likeEscape(), [$like]);
            });
        }
        $total = (clone $query)->count();
        $rows = $query->orderByDesc('last_seen_at')->limit($size)->offset($page * $size)->get();
        $ids = $rows->pluck('install_id')->all();

        $visits = [];
        foreach (DB::table('analytics_events')->whereIn('install_id', $ids)->where('name', 'screen_view')->whereNotNull('screen')
            ->groupBy('install_id', 'screen')->selectRaw('install_id, screen, count(*) as n')->get() as $v) {
            $visits[$v->install_id][$v->screen] = (int) $v->n;
        }
        $events = DB::table('analytics_events')->whereIn('install_id', $ids)->groupBy('install_id')
            ->selectRaw('install_id, count(*) as n')->pluck('n', 'install_id');

        return [
            'items' => $rows->map(fn ($r) => [
                'installId' => $r->install_id,
                'firstSeenAt' => $this->ms($r->first_seen_at), 'lastSeenAt' => $this->ms($r->last_seen_at),
                'openCount' => (int) $r->open_count, 'eventCount' => (int) ($events[$r->install_id] ?? 0),
                'appVersion' => $r->app_version, 'deviceModel' => $r->device_model, 'osVersion' => $r->os_version, 'locale' => $r->locale,
                'userId' => $r->user_id, 'visits' => $visits[$r->install_id] ?? [],
            ])->all(),
            'page' => $page, 'size' => $size, 'total' => $total, 'totalPages' => (int) ceil($total / $size),
        ];
    }

    /**
     * Everything one installation did: totals per screen, tab and event kind, then the timeline launch by launch
     * (newest launch first; events inside a launch oldest first).
     */
    public function installDetail(string $installId): array
    {
        $installId = strtolower($installId);
        $install = Str::isUuid($installId) ? DB::table('analytics_installs')->where('install_id', $installId)->first() : null;
        if ($install === null) {
            throw ApiException::notFound('INSTALL_NOT_FOUND', 'Installation not found');
        }
        $all = DB::table('analytics_events')->where('install_id', $installId)->orderBy('client_time')->orderBy('id')->limit(5000)->get();
        $screenVisits = [];
        $tabTaps = [];
        $kinds = [];
        $launches = [];
        foreach ($all as $e) {
            $props = $e->props === null ? [] : (json_decode($e->props, true) ?: []);
            $kinds[$e->name] = ($kinds[$e->name] ?? 0) + 1;
            if ($e->name === 'screen_view' && $e->screen !== null) {
                $screenVisits[$e->screen] = ($screenVisits[$e->screen] ?? 0) + 1;
            }
            if ($e->name === 'tab_select' && is_string($props['tab'] ?? null)) {
                $tabTaps[$props['tab']] = ($tabTaps[$props['tab']] ?? 0) + 1;
            }
            $launch = $e->open_index ?? 0;
            $launches[$launch]['events'][] = [
                'time' => $this->ms($e->client_time), 'name' => $e->name, 'screen' => $e->screen, 'props' => $props,
            ];
        }
        arsort($screenVisits);
        arsort($tabTaps);
        arsort($kinds);
        krsort($launches);
        $timeline = [];
        foreach ($launches as $index => $data) {
            $events = $data['events'];
            $timeline[] = [
                'openIndex' => $index === 0 ? null : $index, 'startedAt' => $events[0]['time'],
                'endedAt' => $events[count($events) - 1]['time'], 'events' => $events,
            ];
        }

        return [
            'installId' => $install->install_id,
            'firstSeenAt' => $this->ms($install->first_seen_at), 'lastSeenAt' => $this->ms($install->last_seen_at),
            'openCount' => (int) $install->open_count, 'eventCount' => $all->count(),
            'appVersion' => $install->app_version, 'deviceModel' => $install->device_model, 'osVersion' => $install->os_version,
            'locale' => $install->locale, 'platform' => $install->platform, 'userId' => $install->user_id,
            'screenVisits' => $screenVisits, 'tabTaps' => $tabTaps, 'eventKinds' => $kinds, 'launches' => $timeline,
        ];
    }

    private function ms(string $utc): int
    {
        return Carbon::parse($utc, 'UTC')->getTimestampMs();
    }
}
