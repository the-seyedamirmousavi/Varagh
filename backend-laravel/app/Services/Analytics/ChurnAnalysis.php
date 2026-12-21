<?php

namespace App\Services\Analytics;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * «چرا رفتند؟»: for every installation that went away, what its last session looked like and what probably drove the
 * reader off. An installation counts as gone when it stopped checking in (REMOVED, see Retention) or, for versions
 * that do not check in, when it has not been seen for a week (LEFT). When that is noticed its last session is written
 * down for good (install_churn): the screens and actions, the app's own errors and crashes, and the server's errors
 * for that phone in the same minutes (from the request log, which is only kept for a couple of weeks).
 *
 * The probable cause, in this order: a crash; a server error (5xx); a network failure; another error the reader saw in
 * the app; a refused request; otherwise how they used the app (opened it once, never read a book, or read and stopped).
 */
final class ChurnAnalysis
{
    private const FORMAT = 'Y-m-d H:i:s.u';

    public const LEFT_AFTER_DAYS = 7;

    public const CAUSES = [
        'CRASH' => 'اپ بسته شد (کرش)',
        'SERVER_ERROR' => 'خطای سرور',
        'NETWORK' => 'اینترنت یا اتصال',
        'APP_ERROR' => 'خطا در اپ',
        'REQUEST_ERROR' => 'درخواست ناموفق',
        'FIRST_LOOK' => 'فقط یک بار باز کرد',
        'NEVER_READ' => 'هیچ کتابی نخواند',
        'FADED' => 'خواند و کم‌کم رها کرد',
    ];

    /** Causes that point at something we can fix (the rest are about how the app was used). */
    public const FIXABLE = ['CRASH', 'SERVER_ERROR', 'NETWORK', 'APP_ERROR', 'REQUEST_ERROR'];

    /** Events kept in the journey (screens are added from screen_view). */
    private const JOURNEY_EVENTS = [
        'app_open', 'store_search', 'store_book_view', 'store_download', 'book_added', 'book_opened', 'reading_session',
        'login_started', 'login_succeeded', 'login_failed', 'premium_sheet_opened', 'premium_purchase_started',
        'audio_opened', 'app_error', 'app_crash', 'app_background', 'feedback_sent',
    ];

    private string $alive = 'case when last_ping_at is not null and last_ping_at > last_seen_at then last_ping_at else last_seen_at end';

    /**
     * Notices installations that went away since the last call and writes down their last session; marks the ones that
     * came back. Cheap when nothing changed; at most [$max] new ones per call (the rest follow on the next).
     *
     * @return int how many were written
     */
    public function refresh(int $max = 200): int
    {
        $now = Carbon::now('UTC');
        // came back after all (a battery saver let go, or an old version was opened again)
        foreach (DB::table('install_churn as c')->join('analytics_installs as i', 'i.install_id', '=', 'c.install_id')
            ->whereNull('c.returned_at')->selectRaw("c.install_id, c.last_alive_at, {$this->qualified()} as alive")->get() as $r) {
            if (Carbon::parse((string) $r->alive, 'UTC')->greaterThan(Carbon::parse((string) $r->last_alive_at, 'UTC')->addMinute())) {
                DB::table('install_churn')->where('install_id', $r->install_id)->update(['returned_at' => $now->format(self::FORMAT)]);
            }
        }

        $known = DB::table('install_churn')->select('install_id');
        $removed = DB::table('analytics_installs')->whereNotNull('last_ping_at')
            ->whereRaw("({$this->alive}) < ?", [$now->copy()->subDays(Retention::silentDays())->format(self::FORMAT)])
            ->whereNotIn('install_id', $known)->selectRaw("*, {$this->alive} as alive")->limit($max)->get();
        $left = DB::table('analytics_installs')->whereNull('last_ping_at')
            ->where('last_seen_at', '<', $now->copy()->subDays(self::LEFT_AFTER_DAYS)->format(self::FORMAT))
            ->whereNotIn('install_id', $known)->selectRaw('*, last_seen_at as alive')->orderByDesc('last_seen_at')
            ->limit(max(0, $max - $removed->count()))->get();

        $written = 0;
        foreach ([['REMOVED', $removed], ['LEFT', $left]] as [$kind, $rows]) {
            foreach ($rows as $install) {
                $a = $this->analyse($install, Carbon::parse((string) $install->alive, 'UTC'));
                DB::table('install_churn')->insertOrIgnore([
                    'install_id' => $install->install_id, 'kind' => $kind,
                    'last_alive_at' => Carbon::parse((string) $install->alive, 'UTC')->format(self::FORMAT),
                    'detected_at' => $now->format(self::FORMAT), 'open_count' => (int) $install->open_count,
                    'days_used' => max(0, (int) Carbon::parse((string) $install->first_seen_at, 'UTC')->diffInDays(Carbon::parse((string) $install->alive, 'UTC'))),
                    'cause' => $a['cause'], 'cause_detail' => mb_substr((string) $a['detail'], 0, 200) ?: null,
                    'last_screen' => $a['lastScreen'], 'app_version' => $install->app_version, 'device_model' => $install->device_model,
                    'user_id' => $install->user_id,
                    'journey' => json_encode($a['journey'], JSON_UNESCAPED_UNICODE), 'errors' => json_encode($a['errors'], JSON_UNESCAPED_UNICODE),
                ]);
                $written++;
            }
        }

        return $written;
    }

    /**
     * The last session of one installation and its probable cause.
     *
     * @return array{cause: string, detail: ?string, lastScreen: ?string, journey: list<array>, errors: list<array>}
     */
    public function analyse(object $install, Carbon $aliveAt): array
    {
        $id = $install->install_id;
        $lastOpen = DB::table('analytics_events')->where('install_id', $id)->max('open_index');
        $session = DB::table('analytics_events')->where('install_id', $id)
            ->when($lastOpen !== null, fn ($q) => $q->where('open_index', $lastOpen),
                fn ($q) => $q->where('client_time', '>=', $aliveAt->copy()->subHours(3)->format(self::FORMAT)))
            ->orderBy('client_time')->orderBy('id')->limit(400)->get(['name', 'screen', 'props', 'client_time']);
        // a crash is reported at the next start: look one session back too
        $crashes = DB::table('analytics_events')->where('install_id', $id)->where('name', 'app_crash')
            ->when($lastOpen !== null, fn ($q) => $q->where('open_index', '>=', (int) $lastOpen - 1))
            ->orderByDesc('client_time')->limit(3)->get(['props', 'client_time', 'screen']);

        $start = $session->isNotEmpty() ? Carbon::parse((string) $session->first()->client_time, 'UTC') : $aliveAt->copy()->subHour();
        $server = DB::table('api_logs')->where('install_id', $id)->where('status', '>=', 400)
            ->where(fn ($w) => $w->whereNull('error_code')->orWhere('error_code', '!=', 'TOKEN_EXPIRED'))
            ->whereBetween('created_at', [$start->copy()->subMinutes(5)->format('Y-m-d H:i:s'), $aliveAt->copy()->addMinutes(10)->format('Y-m-d H:i:s')])
            ->orderBy('id')->limit(40)->get(['method', 'path', 'status', 'error_code', 'created_at']);

        $journey = [];
        $errors = [];
        $lastScreen = null;
        $push = function (int $t, string $k, string $v) use (&$journey) {
            $prev = end($journey);
            if ($prev !== false && $prev['k'] === $k && $prev['v'] === $v) {
                return; // the same step twice in a row says nothing more
            }
            $journey[] = ['t' => $t, 'k' => $k, 'v' => $v];
        };
        foreach ($session as $e) {
            $t = Carbon::parse((string) $e->client_time, 'UTC')->getTimestampMs();
            $p = $e->props === null ? [] : (json_decode((string) $e->props, true) ?: []);
            if ($e->name === 'screen_view' && $e->screen) {
                $lastScreen = $e->screen;
                $push($t, 'screen', $e->screen);
            } elseif ($e->name === 'app_error') {
                $sig = 'app:'.($p['where'] ?? '?').'/'.($p['kind'] ?? '?').(isset($p['code']) ? '/'.$p['code'] : '').(isset($p['error_code']) ? '/'.$p['error_code'] : '');
                $errors[] = ['t' => $t, 'source' => 'app', 'kind' => (string) ($p['kind'] ?? 'other'), 'sig' => $sig];
                $push($t, 'error', $sig);
            } elseif (in_array($e->name, self::JOURNEY_EVENTS, true) && $e->name !== 'app_crash') {
                $what = $p['title'] ?? $p['query'] ?? null;
                $push($t, 'event', $e->name.($what !== null ? ' · '.mb_substr((string) $what, 0, 40) : ''));
            }
        }
        foreach ($crashes as $c) {
            $p = $c->props === null ? [] : (json_decode((string) $c->props, true) ?: []);
            $t = isset($p['crashed_at']) && (int) $p['crashed_at'] > 0 ? (int) $p['crashed_at'] : Carbon::parse((string) $c->client_time, 'UTC')->getTimestampMs();
            $sig = 'crash:'.($p['exception'] ?? '?').'@'.($p['at'] ?? '?');
            $errors[] = ['t' => $t, 'source' => 'crash', 'kind' => 'crash', 'sig' => $sig, 'screen' => $c->screen];
            $journey[] = ['t' => $t, 'k' => 'crash', 'v' => $sig];
        }
        foreach ($server as $s) {
            $t = Carbon::parse((string) $s->created_at, 'UTC')->getTimestampMs();
            $sig = self::signature((int) $s->status, (string) $s->method, (string) $s->path, $s->error_code);
            $errors[] = ['t' => $t, 'source' => 'server', 'kind' => $s->status >= 500 ? 'server' : 'request', 'sig' => $sig];
            $journey[] = ['t' => $t, 'k' => 'server', 'v' => $sig];
        }
        usort($journey, fn ($a, $b) => $a['t'] <=> $b['t']);
        $journey = array_slice($journey, -60);
        $lastScreen ??= $session->last()?->screen;

        [$cause, $detail] = $this->cause($install, $errors);

        return ['cause' => $cause, 'detail' => $detail, 'lastScreen' => $lastScreen, 'journey' => $journey, 'errors' => $errors];
    }

    /** @return array{0: string, 1: ?string} */
    private function cause(object $install, array $errors): array
    {
        $first = fn (callable $f) => collect($errors)->first($f);
        if ($e = $first(fn ($e) => $e['source'] === 'crash')) {
            return ['CRASH', $e['sig']];
        }
        if ($e = $first(fn ($e) => $e['source'] === 'server' && $e['kind'] === 'server')) {
            return ['SERVER_ERROR', $e['sig']];
        }
        if ($e = $first(fn ($e) => $e['source'] === 'app' && $e['kind'] === 'network')) {
            return ['NETWORK', $e['sig']];
        }
        if ($e = $first(fn ($e) => $e['source'] === 'app')) {
            return ['APP_ERROR', $e['sig']];
        }
        if ($e = $first(fn ($e) => $e['source'] === 'server')) {
            return ['REQUEST_ERROR', $e['sig']];
        }
        if ((int) $install->open_count <= 1) {
            return ['FIRST_LOOK', null];
        }
        $read = DB::table('analytics_events')->where('install_id', $install->install_id)->whereIn('name', ['book_opened', 'reading_session'])->exists()
            || DB::table('analytics_reading_days')->where('install_id', $install->install_id)->exists();

        return $read ? ['FADED', null] : ['NEVER_READ', null];
    }

    private const WHERE = [
        'store_list' => 'بار نشدن فروشگاه', 'store_list_more' => 'بار نشدن ادامهٔ فهرست فروشگاه', 'store_book' => 'بار نشدن صفحهٔ کتاب',
        'store_download' => 'دانلود کتاب', 'reader_open' => 'باز نشدن کتاب',
    ];

    private const KINDS = [
        'network' => 'اینترنت وصل نبود', 'server' => 'خطای سرور', 'rejected' => 'سرور نپذیرفت', 'forbidden' => 'اجازه نداشت',
        'not_found' => 'پیدا نشد', 'corrupt_download' => 'فایل خراب رسید', 'invalid_file' => 'PDF خوانا نبود',
        'file_unavailable' => 'فایل روی گوشی نبود', 'unauthorized' => 'نیاز به ورود', 'other' => 'خطای ناشناخته',
    ];

    /** A failure in words for the panel: «دانلود کتاب: اینترنت وصل نبود», «خطای سرور ۵۰۰ · GET /v1/books/{id}/content». */
    public static function describe(string $sig): string
    {
        if (str_starts_with($sig, 'app:')) {
            $parts = explode('/', substr($sig, 4));
            $where = self::WHERE[$parts[0]] ?? $parts[0];
            $kind = self::KINDS[$parts[1] ?? 'other'] ?? ($parts[1] ?? '');

            return $where.': '.$kind.(isset($parts[2]) ? ' ('.implode(' ', array_slice($parts, 2)).')' : '');
        }
        if (str_starts_with($sig, 'crash:')) {
            return 'کرش: '.substr($sig, 6);
        }
        $status = (int) $sig;

        return ($status >= 500 ? 'خطای سرور ' : 'درخواست ناموفق ').$sig;
    }

    /** "500 GET /v1/books/{id}/content": ids and numbers folded, so the same failure on any book counts once. */
    public static function signature(int $status, string $method, string $path, ?string $code): string
    {
        $path = preg_replace('/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/i', '{id}', $path);
        $path = preg_replace('#/\d+(?=/|$)#', '/{n}', (string) $path);

        return trim($status.' '.strtoupper($method).' '.$path.($code ? ' '.$code : ''));
    }

    /**
     * Everything the panel shows for the installations that went away in the last [$days] days.
     *
     * @param  ?string  $kind  REMOVED, LEFT or null for both
     */
    public function report(int $days = 30, ?string $kind = null, ?string $cause = null): array
    {
        $this->refresh();
        $since = Carbon::now('UTC')->subDays(min(max($days, 1), 365))->startOfDay();
        $base = fn () => DB::table('install_churn')->whereNull('returned_at')->where('last_alive_at', '>=', $since->format(self::FORMAT))
            ->when($kind, fn ($q) => $q->where('kind', $kind));

        $total = $base()->count();
        $byCause = $base()->groupBy('cause')->selectRaw('cause, count(*) as n')->pluck('n', 'cause')->map(fn ($n) => (int) $n)->all();
        arsort($byCause);
        $byScreen = $base()->whereNotNull('last_screen')->groupBy('last_screen')->selectRaw('last_screen, count(*) as n')
            ->orderByDesc('n')->limit(10)->pluck('n', 'last_screen')->map(fn ($n) => (int) $n)->all();
        $byVersion = $base()->groupBy('app_version')->selectRaw('app_version, count(*) as n')->orderByDesc('n')->limit(8)
            ->pluck('n', 'app_version')->map(fn ($n) => (int) $n)->all();
        $byOpens = $base()->selectRaw("case when open_count <= 1 then '1' when open_count <= 3 then '2-3' when open_count <= 10 then '4-10' else '11+' end as b, count(*) as n")
            ->groupByRaw('1')->pluck('n', 'b')->map(fn ($n) => (int) $n)->all();

        // which errors the leavers met, against how many of the phones that stayed met the same
        $signatures = [];
        foreach ($base()->get(['install_id', 'errors']) as $r) {
            foreach (array_unique(array_column(json_decode((string) $r->errors, true) ?: [], 'sig')) as $sig) {
                $signatures[$sig] = ($signatures[$sig] ?? 0) + 1;
            }
        }
        arsort($signatures);
        $stayed = $this->stayedHits(array_slice(array_keys($signatures), 0, 15));
        $errorRows = [];
        foreach (array_slice($signatures, 0, 15, true) as $sig => $n) {
            $errorRows[] = ['sig' => $sig, 'left' => $n, 'leftShare' => $total ? round($n / $total * 100, 1) : 0,
                'stayedShare' => $stayed['total'] ? round(($stayed['hits'][$sig] ?? 0) / $stayed['total'] * 100, 1) : null];
        }

        $daily = [];
        $perDay = $base()->get(['last_alive_at', 'cause'])->groupBy(fn ($r) => substr((string) $r->last_alive_at, 0, 10));
        for ($d = $since->copy(); $d->lessThanOrEqualTo(Carbon::now('UTC')); $d->addDay()) {
            $rows = $perDay->get($d->toDateString(), collect());
            $daily[] = ['day' => $d->toDateString(), 'total' => $rows->count(),
                'fixable' => $rows->filter(fn ($r) => in_array($r->cause, self::FIXABLE, true))->count()];
        }

        $list = $base()->when($cause, fn ($q) => $q->where('cause', $cause))->orderByDesc('last_alive_at')->limit(100)->get()
            ->map(fn ($r) => [
                'installId' => $r->install_id, 'kind' => $r->kind, 'lastAliveAt' => Carbon::parse((string) $r->last_alive_at, 'UTC')->getTimestampMs(),
                'openCount' => (int) $r->open_count, 'daysUsed' => (int) $r->days_used, 'cause' => $r->cause, 'detail' => $r->cause_detail,
                'lastScreen' => $r->last_screen, 'appVersion' => $r->app_version, 'deviceModel' => $r->device_model, 'userId' => $r->user_id,
                'journey' => json_decode((string) $r->journey, true) ?: [],
            ])->all();
        $feedback = $list === [] ? collect() : DB::table('feedback')->whereIn('install_id', array_column($list, 'installId'))
            ->orderByDesc('created_at')->get(['install_id', 'rating', 'category', 'message'])->groupBy('install_id');
        foreach ($list as &$row) {
            $f = $feedback->get($row['installId'])?->first();
            $row['feedback'] = $f === null ? null : ['rating' => $f->rating, 'category' => $f->category, 'message' => $f->message];
        }
        unset($row);

        $fixable = array_sum(array_intersect_key($byCause, array_flip(self::FIXABLE)));

        return [
            'days' => $days, 'total' => $total, 'fixable' => $fixable, 'fixableShare' => $total ? round($fixable / $total * 100) : 0,
            'removed' => $base()->where('kind', 'REMOVED')->count(), 'left' => $base()->where('kind', 'LEFT')->count(),
            'byCause' => $byCause, 'byScreen' => $byScreen, 'byVersion' => $byVersion, 'byOpens' => $byOpens,
            'errors' => $errorRows, 'daily' => $daily, 'list' => $list,
        ];
    }

    /**
     * How many phones that are still around met each of [$signatures] in the request log (its whole window).
     *
     * @return array{total: int, hits: array<string, int>}
     */
    private function stayedHits(array $signatures): array
    {
        $gone = DB::table('install_churn')->whereNull('returned_at')->pluck('install_id')->flip();
        $seen = DB::table('api_logs')->whereNotNull('install_id')->distinct()->pluck('install_id')
            ->reject(fn ($i) => $gone->has($i))->count();
        $hits = [];
        $wanted = array_flip(array_filter($signatures, fn ($s) => ! str_starts_with($s, 'app:') && ! str_starts_with($s, 'crash:')));
        if ($wanted !== []) {
            foreach (DB::table('api_logs')->whereNotNull('install_id')->where('status', '>=', 400)
                ->where(fn ($w) => $w->whereNull('error_code')->orWhere('error_code', '!=', 'TOKEN_EXPIRED'))
                ->limit(50000)->get(['install_id', 'method', 'path', 'status', 'error_code']) as $r) {
                if ($gone->has($r->install_id)) {
                    continue;
                }
                $sig = self::signature((int) $r->status, (string) $r->method, (string) $r->path, $r->error_code);
                if (isset($wanted[$sig])) {
                    $hits[$sig][$r->install_id] = true;
                }
            }
        }
        // the app's own errors and crashes, from the event log
        foreach (DB::table('analytics_events')->whereIn('name', ['app_error', 'app_crash'])->where('received_at', '>=', Carbon::now('UTC')->subDays(90)->format(self::FORMAT))
            ->limit(50000)->get(['install_id', 'name', 'props']) as $e) {
            if ($gone->has($e->install_id)) {
                continue;
            }
            $p = $e->props === null ? [] : (json_decode((string) $e->props, true) ?: []);
            $sig = $e->name === 'app_crash'
                ? 'crash:'.($p['exception'] ?? '?').'@'.($p['at'] ?? '?')
                : 'app:'.($p['where'] ?? '?').'/'.($p['kind'] ?? '?').(isset($p['code']) ? '/'.$p['code'] : '').(isset($p['error_code']) ? '/'.$p['error_code'] : '');
            if (in_array($sig, $signatures, true)) {
                $hits[$sig][$e->install_id] = true;
            }
        }
        $stillAround = DB::table('analytics_installs')->whereNotIn('install_id', $gone->keys()->all())->count();

        return ['total' => max($seen, $stillAround), 'hits' => array_map('count', $hits)];
    }

    private function qualified(): string
    {
        return 'case when i.last_ping_at is not null and i.last_ping_at > i.last_seen_at then i.last_ping_at else i.last_seen_at end';
    }
}
