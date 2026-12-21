<?php

namespace App\Services\Analytics;

use App\Support\ApiException;
use App\Support\Sql;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Usage analytics: what readers do in the app, so the product can follow real needs. The app sends small
 * batches of events tagged with an anonymous install id; this class stores them, keeps one row per
 * install (with how many times it was opened) and answers the admin's questions.
 *
 * The data is whatever the app chooses to report (screens, searches, titles of books added) and is
 * personal data under most laws: it is switchable (varagh.analytics.enabled), the app asks for consent and
 * can delete everything of one install (deleteInstall), and old events are purged after retention_days.
 */
class AnalyticsService
{
    private const MAX_PROPS = 12;

    private const MAX_VALUE = 200;

    private const FORMAT = 'Y-m-d H:i:s.u';

    public function enabled(): bool
    {
        return (bool) config('varagh.analytics.enabled');
    }

    // ------------------------------------------------------------------ ingestion

    /** @return array{accepted: int, duplicates: int} */
    public function ingest(array $request, ?string $userId): array
    {
        if (! $this->enabled()) {
            throw ApiException::notFound('ANALYTICS_DISABLED', 'Analytics are switched off');
        }
        $now = Carbon::now('UTC');
        $nowText = $now->format(self::FORMAT);
        $installId = strtolower($request['installId']);

        return DB::transaction(function () use ($request, $userId, $now, $nowText, $installId) {
            DB::table('analytics_installs')->insertOrIgnore([
                'install_id' => $installId, 'first_seen_at' => $nowText, 'last_seen_at' => $nowText, 'open_count' => 0,
            ]);
            $update = array_filter([
                'platform' => $this->clip($request['platform'] ?? null, 16),
                'os_version' => $this->clip($request['osVersion'] ?? null, 32),
                'app_version' => $this->clip($request['appVersion'] ?? null, 32),
                'device_model' => $this->clip($request['deviceModel'] ?? null, 64),
                'locale' => $this->clip($request['locale'] ?? null, 16),
                'user_id' => $userId,
            ], fn ($v) => $v !== null);
            DB::table('analytics_installs')->where('install_id', $installId)->update($update + ['last_seen_at' => $nowText]);

            $accepted = 0;
            $maxOpenIndex = 0;
            $earliest = $now->copy();
            foreach ($request['events'] as $e) {
                $clientTime = $this->clamp(Carbon::createFromTimestampMsUTC((int) $e['clientTime']), $now);
                $openIndex = isset($e['openIndex']) && $e['openIndex'] >= 1 && $e['openIndex'] <= 1_000_000 ? (int) $e['openIndex'] : null;
                $inserted = DB::table('analytics_events')->insertOrIgnore([
                    'event_id' => strtolower($e['eventId']), 'install_id' => $installId,
                    'session_id' => $request['sessionId'] ?? null, 'user_id' => $userId,
                    'name' => $e['name'], 'screen' => $this->clip($e['screen'] ?? null, 48),
                    'props' => $this->propsJson($e['props'] ?? null), 'open_index' => $openIndex,
                    'client_time' => $clientTime->format(self::FORMAT), 'received_at' => $nowText,
                ]);
                if ($inserted === 1) {
                    $accepted++;
                    if ($e['name'] === 'reading_session' && is_array($e['props'] ?? null)) {
                        AnalyticsReading::record($installId, $clientTime, $e['props']); // adds to this device's reading time for the day
                    }
                    if ($openIndex !== null) {
                        $maxOpenIndex = max($maxOpenIndex, $openIndex);
                    }
                    if ($clientTime->isBefore($earliest)) {
                        $earliest = $clientTime;
                    }
                }
            }
            $row = DB::table('analytics_installs')->where('install_id', $installId)->first();
            $first = Carbon::parse($row->first_seen_at, 'UTC');
            DB::table('analytics_installs')->where('install_id', $installId)->update([
                'open_count' => max((int) $row->open_count, $maxOpenIndex),
                'first_seen_at' => ($earliest->isBefore($first) ? $earliest : $first)->format(self::FORMAT),
            ]);

            return ['accepted' => $accepted, 'duplicates' => count($request['events']) - $accepted];
        });
    }

    /** Deletes everything stored about one install (the reader switched analytics off and asked for erasure). */
    public function deleteInstall(string $installId): void
    {
        $installId = strtolower($installId);
        DB::transaction(function () use ($installId) {
            DB::table('analytics_events')->where('install_id', $installId)->delete();
            DB::table('analytics_reading_days')->where('install_id', $installId)->delete();
            DB::table('push_deliveries')->where('install_id', $installId)->delete();
            DB::table('install_churn')->where('install_id', $installId)->delete();
            DB::table('feedback')->where('install_id', $installId)->delete();
            DB::table('analytics_installs')->where('install_id', $installId)->delete();
        });
    }

    public function purge(): void
    {
        $cutoff = Carbon::now('UTC')->subDays(max((int) config('varagh.analytics.retention_days'), 1))->format(self::FORMAT);
        $events = DB::table('analytics_events')->where('received_at', '<', $cutoff)->delete();
        $installs = DB::table('analytics_installs')->where('last_seen_at', '<', $cutoff)->delete();
        DB::table('analytics_reading_days')->where('day', '<', substr($cutoff, 0, 10))->delete();
        if ($events > 0 || $installs > 0) {
            Log::info("Analytics retention removed {$events} events and {$installs} installs");
        }
    }

    private function clamp(Carbon $t, Carbon $now): Carbon
    {
        if ($t->isBefore($now->copy()->subDays(30))) {
            return $now->copy()->subDays(30);
        }

        return $t->isAfter($now->copy()->addMinutes(5)) ? $now->copy() : $t;
    }

    private function clip(?string $v, int $max): ?string
    {
        if ($v === null) {
            return null;
        }
        $t = trim($v);

        return $t === '' ? null : mb_substr($t, 0, $max);
    }

    /** Only flat scalar values under tidy keys are kept; anything else is dropped rather than rejected. */
    private function propsJson(mixed $props): ?string
    {
        if (! is_array($props) || $props === []) {
            return null;
        }
        $clean = [];
        foreach ($props as $key => $value) {
            if (count($clean) >= self::MAX_PROPS) {
                break;
            }
            if (! is_string($key) || ! preg_match('/^[a-z0-9_]{1,32}$/', $key) || $value === null) {
                continue;
            }
            if (is_string($value)) {
                $clean[$key] = mb_substr($value, 0, self::MAX_VALUE);
            } elseif (is_int($value) || is_float($value) || is_bool($value)) {
                $clean[$key] = $value;
            }
        }

        return $clean === [] ? null : json_encode($clean, JSON_UNESCAPED_UNICODE);
    }

    // ------------------------------------------------------------------ admin queries

    public function summary(int $days): array
    {
        $range = min(max($days, 1), 365);
        $now = Carbon::now('UTC');
        $since = $now->copy()->subDays($range)->format(self::FORMAT);

        $installs = DB::table('analytics_installs')->count();
        $fresh = DB::table('analytics_installs')->where('first_seen_at', '>=', $since)->count();
        $opens = (int) DB::table('analytics_installs')->sum('open_count');
        $returning = DB::table('analytics_installs')->where('open_count', '>=', 2)->count();

        $buckets = DB::table('analytics_installs')
            ->selectRaw("case when open_count <= 1 then '1' when open_count <= 3 then '2-3' when open_count <= 10 then '4-10' when open_count <= 30 then '11-30' else '31+' end as label, count(*) as n, min(open_count) as lo")
            ->groupByRaw('1')->orderBy('lo')->get()
            ->map(fn ($r) => ['label' => $r->label, 'installs' => (int) $r->n])->all();

        // What brand-new readers did during their very first launch.
        $firstSession = DB::table('analytics_events as e')
            ->join('analytics_installs as i', 'i.install_id', '=', 'e.install_id')
            ->where('e.open_index', 1)->where('i.first_seen_at', '>=', $since)
            ->groupBy('e.name')->orderByDesc('u')->orderByDesc('n')->limit(40)
            ->selectRaw('e.name as name, count(*) as n, count(distinct e.install_id) as u')->get();

        $inRange = fn () => DB::table('analytics_events')->where('received_at', '>=', $since);
        $topEvents = $inRange()->groupBy('name')->orderByDesc('n')->limit(50)
            ->selectRaw('name, count(*) as n, count(distinct install_id) as u')->get();
        $topScreens = $inRange()->whereNotNull('screen')->groupBy('screen')->orderByDesc('n')->limit(30)
            ->selectRaw('screen as name, count(*) as n, count(distinct install_id) as u')->get();
        $topSearches = $this->foldByDetail(
            $inRange()->where('name', 'store_search')->whereNotNull('props->query')->groupBy('props->query')
                ->select('props->query as detail')->selectRaw('count(*) as n, count(distinct install_id) as u')->get(),
            fn () => 'store_search', true, 50);
        $topBooks = $this->foldByDetail(
            $inRange()->whereIn('name', ['book_added', 'book_opened', 'store_download'])->whereNotNull('props->title')
                ->groupBy('name', 'props->title')->select('name', 'props->title as detail')
                ->selectRaw('count(*) as n, count(distinct install_id) as u')->get(),
            fn ($r) => $r->name, false, 60);
        $topGenres = $this->foldByDetail(
            $inRange()->whereNotNull('props->genre')->groupBy('name', 'props->genre')->select('name', 'props->genre as detail')
                ->selectRaw('count(*) as n, count(distinct install_id) as u')->get(),
            fn ($r) => $r->name, false, 30);

        return [
            'days' => $range,
            'installsTotal' => $installs,
            'installsNew' => $fresh,
            'active1d' => DB::table('analytics_installs')->where('last_seen_at', '>=', $now->copy()->subDay()->format(self::FORMAT))->count(),
            'active7d' => DB::table('analytics_installs')->where('last_seen_at', '>=', $now->copy()->subDays(7)->format(self::FORMAT))->count(),
            'active30d' => DB::table('analytics_installs')->where('last_seen_at', '>=', $now->copy()->subDays(30)->format(self::FORMAT))->count(),
            'opensTotal' => $opens,
            'opensPerInstall' => $installs === 0 ? 0 : round($opens / $installs, 2),
            'returningInstalls' => $returning,
            'openCountBuckets' => $buckets,
            'newInstallsInRange' => $fresh,
            'firstSessionActions' => $firstSession->map(fn ($r) => $this->row($r->name, null, $r))->all(),
            'topEvents' => $topEvents->map(fn ($r) => $this->row($r->name, null, $r))->all(),
            'topScreens' => $topScreens->map(fn ($r) => $this->row($r->name, null, $r))->all(),
            'topSearches' => $topSearches,
            'topBooks' => $topBooks,
            'topGenres' => $topGenres,
            'daily' => $this->daily($since, $now),
        ];
    }

    /** @return list<array{day: string, activeInstalls: int, opens: int, newInstalls: int}> */
    private function daily(string $since, Carbon $now): array
    {
        $day = fn (string $col) => Sql::day($col);
        $events = DB::table('analytics_events')->where('received_at', '>=', $since)->groupByRaw($day('received_at'))
            ->selectRaw($day('received_at').' as day, count(distinct install_id) as active, sum(case when name = \'app_open\' then 1 else 0 end) as opens')
            ->get()->keyBy('day');
        $new = DB::table('analytics_installs')->where('first_seen_at', '>=', $since)->groupByRaw($day('first_seen_at'))
            ->selectRaw($day('first_seen_at').' as day, count(*) as n')->get()->keyBy('day');
        $rows = [];
        for ($d = Carbon::parse($since, 'UTC')->startOfDay(); $d->lessThanOrEqualTo($now); $d->addDay()) {
            $key = $d->toDateString();
            $rows[] = [
                'day' => $key,
                'activeInstalls' => (int) ($events[$key]->active ?? 0),
                'opens' => (int) ($events[$key]->opens ?? 0),
                'newInstalls' => (int) ($new[$key]->n ?? 0),
            ];
        }

        return $rows;
    }

    /** Groups rows whose detail only differs by letter case (Persian text has none, Latin queries do). */
    private function foldByDetail($rows, callable $name, bool $lower, int $limit): array
    {
        $merged = [];
        foreach ($rows as $r) {
            $detail = $lower ? mb_strtolower((string) $r->detail) : (string) $r->detail;
            $key = $name($r).'|'.$detail;
            $merged[$key] ??= ['name' => $name($r), 'detail' => $detail, 'count' => 0, 'installs' => 0];
            $merged[$key]['count'] += (int) $r->n;
            $merged[$key]['installs'] += (int) $r->u; // an upper bound when case variants were merged
        }
        usort($merged, fn ($a, $b) => $b['count'] <=> $a['count']);

        return array_slice(array_values($merged), 0, $limit);
    }

    private function row(string $name, ?string $detail, object $r): array
    {
        return ['name' => $name, 'detail' => $detail, 'count' => (int) $r->n, 'installs' => (int) $r->u];
    }

    public function installs(int $page, int $size): array
    {
        $limit = min(max($size, 1), 200);
        $rows = DB::table('analytics_installs')->orderByDesc('last_seen_at')->limit($limit)->offset(max($page, 0) * $limit)->get();
        $counts = DB::table('analytics_events')->whereIn('install_id', $rows->pluck('install_id'))->groupBy('install_id')
            ->selectRaw('install_id, count(*) as n')->pluck('n', 'install_id');

        return $rows->map(fn ($r) => [
            'installId' => $r->install_id,
            'firstSeenAt' => Carbon::parse($r->first_seen_at, 'UTC')->getTimestampMs(),
            'lastSeenAt' => Carbon::parse($r->last_seen_at, 'UTC')->getTimestampMs(),
            'openCount' => (int) $r->open_count,
            'eventCount' => (int) ($counts[$r->install_id] ?? 0),
            'platform' => $r->platform, 'osVersion' => $r->os_version, 'appVersion' => $r->app_version,
            'deviceModel' => $r->device_model, 'locale' => $r->locale, 'userId' => $r->user_id,
        ])->all();
    }

    /** @param  array{installId?: ?string, name?: ?string, from?: ?Carbon, to?: ?Carbon, firstLaunchOnly?: bool}  $filter */
    public function events(array $filter, int $page, int $size): array
    {
        $limit = min(max($size, 1), 500);
        $rows = $this->filtered($filter)->orderByDesc('e.client_time')->orderByDesc('e.id')
            ->limit($limit)->offset(max($page, 0) * $limit)->select('e.*')->get();

        return $rows->map(fn ($r) => [
            'id' => (int) $r->id,
            'installId' => $r->install_id,
            'sessionId' => $r->session_id,
            'userId' => $r->user_id,
            'name' => $r->name,
            'screen' => $r->screen,
            'openIndex' => $r->open_index === null ? null : (int) $r->open_index,
            'clientTime' => Carbon::parse($r->client_time, 'UTC')->getTimestampMs(),
            'receivedAt' => Carbon::parse($r->received_at, 'UTC')->getTimestampMs(),
            'props' => $r->props === null ? null : json_decode($r->props, true),
        ])->all();
    }

    /** Streams the raw log, oldest first, to [$sink]; capped so an export cannot exhaust the server. */
    public function export(array $filter, int $maxRows, callable $sink): void
    {
        $query = $this->filtered($filter)
            ->leftJoin('analytics_installs as i', 'i.install_id', '=', 'e.install_id')
            ->orderBy('e.client_time')->orderBy('e.id')->limit(min(max($maxRows, 1), 500_000))
            ->select('e.*', 'i.platform', 'i.os_version', 'i.app_version', 'i.device_model', 'i.locale', 'i.open_count as install_open_count');
        foreach ($query->cursor() as $row) {
            $sink($row);
        }
    }

    private function filtered(array $f): \Illuminate\Database\Query\Builder
    {
        $q = DB::table('analytics_events as e');
        if (! empty($f['installId'])) {
            $q->where('e.install_id', strtolower($f['installId']));
        }
        if (! empty($f['name'])) {
            $q->where('e.name', $f['name']);
        }
        if (! empty($f['from'])) {
            $q->where('e.client_time', '>=', $f['from']->copy()->utc()->format(self::FORMAT));
        }
        if (! empty($f['to'])) {
            $q->where('e.client_time', '<', $f['to']->copy()->utc()->format(self::FORMAT));
        }
        if (! empty($f['firstLaunchOnly'])) {
            $q->where('e.open_index', 1);
        }

        return $q;
    }
}
