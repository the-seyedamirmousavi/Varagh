<?php

namespace App\Services\Roadmap;

use App\Models\Book;
use App\Services\Accounting\AccountingService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * «نقشهٔ اهداف»: the phases in resources/roadmap.json (every text and number comes from that file), each criterion
 * measured from the database, and where we are on the way.
 *
 * - A phase's progress is the mean of min(value / target, 1) over its criteria ("<" criteria the other way round).
 * - The current phase is the first one whose criteria are not all met, unless the admin chose one by hand.
 * - The whole way = the weights of the phases behind us + the current phase's weight × its progress.
 * Measurements are kept for an hour. A criterion the database cannot answer yet ("بدون داده") can be filled in by hand.
 */
class Roadmap
{
    private const SETTINGS_KEY = 'roadmap';

    private const CACHE_KEY = 'roadmap:metrics';

    public function __construct(private readonly AccountingService $accounting)
    {
    }

    /** The phases as written in resources/roadmap.json. */
    public static function definition(): array
    {
        $path = resource_path('roadmap.json');
        $data = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;

        return is_array($data['phases'] ?? null) ? $data['phases'] : [];
    }

    /** Every metric any phase uses, measured (null: no data yet). Kept for an hour. */
    public function measured(): array
    {
        return Cache::remember(self::CACHE_KEY, 3600, function () {
            Cache::put(self::CACHE_KEY.':at', Carbon::now()->toIso8601String(), 3600);
            $out = [];
            foreach (self::definition() as $phase) {
                foreach ($phase['criteria'] ?? [] as $c) {
                    $metric = (string) ($c['metric'] ?? '');
                    if ($metric !== '' && ! array_key_exists($metric, $out)) {
                        try {
                            $out[$metric] = $this->measure($metric);
                        } catch (Throwable) {
                            $out[$metric] = null; // a table not there yet on an old database: no data
                        }
                    }
                }
            }

            return $out;
        });
    }

    /** The map: phases with their criteria, progress and status, the current phase and the whole way. */
    public function state(): array
    {
        $settings = self::settings();
        $measured = $this->measured();
        $manual = (array) ($settings['manual'] ?? []);
        $phases = [];
        foreach (self::definition() as $p) {
            $rows = [];
            foreach ($p['criteria'] ?? [] as $c) {
                $metric = (string) $c['metric'];
                $auto = $measured[$metric] ?? null;
                $value = $auto ?? (isset($manual[$metric]) ? (float) $manual[$metric] : null);
                $target = (float) $c['target'];
                $less = ($c['op'] ?? '>=') === '<';
                $met = $value !== null && ($less ? $value < $target : $value >= $target);
                $ratio = $value === null ? 0.0 : ($less ? ($value <= 0 ? 1.0 : min($target / $value, 1.0)) : ($target <= 0 ? 1.0 : min($value / $target, 1.0)));
                $rows[] = $c + [
                    'value' => $value, 'met' => $met, 'ratio' => max(0.0, $ratio),
                    'source' => $auto !== null ? 'auto' : ($value !== null ? 'manual' : 'none'),
                ];
            }
            $progress = $rows === [] ? 1.0 : array_sum(array_column($rows, 'ratio')) / count($rows);
            $phases[] = array_merge($p, ['criteria' => $rows, 'progress' => $progress, 'allMet' => $rows === [] || ! in_array(false, array_column($rows, 'met'), true)]);
        }

        $chosen = $settings['phase'] ?? null;
        $current = $chosen !== null ? array_search($chosen, array_column($phases, 'id'), true) : false;
        if ($current === false) {
            $chosen = null;
            $current = count($phases);
            foreach ($phases as $i => $p) {
                if (! $p['allMet']) {
                    $current = $i;
                    break;
                }
            }
        }
        $whole = 0.0;
        foreach ($phases as $i => &$p) {
            $p['status'] = $i < $current ? 'done' : ($i === $current ? 'current' : 'locked');
            $whole += $i < $current ? (float) $p['weight'] : ($i === $current ? (float) $p['weight'] * $p['progress'] : 0.0);
        }
        unset($p);
        $total = array_sum(array_map(fn ($p) => (float) $p['weight'], $phases)) ?: 100.0;

        return [
            'phases' => $phases,
            'current' => $phases[$current] ?? null,
            'currentIndex' => $current,
            'chosenByHand' => $chosen !== null,
            'whole' => min(1.0, $whole / $total),
            'daysInPhase' => $this->daysIn($phases[$current]['id'] ?? 'DONE'),
            'measuredAt' => Carbon::parse(Cache::get(self::CACHE_KEY.':at') ?? Carbon::now()->toIso8601String()),
        ];
    }

    /** A value for a criterion the database cannot measure yet (null removes it). */
    public function setManual(string $metric, ?float $value): void
    {
        $s = self::settings();
        if ($value === null) {
            unset($s['manual'][$metric]);
        } else {
            $s['manual'][$metric] = $value;
        }
        self::save($s);
    }

    /** The current phase chosen by hand, or null to work it out from the criteria. */
    public function setPhase(?string $id): void
    {
        $s = self::settings();
        $s['phase'] = $id;
        self::save($s);
    }

    /** Measure again now instead of waiting for the hour. */
    public function refresh(): void
    {
        Cache::forget(self::CACHE_KEY);
        Cache::forget(self::CACHE_KEY.':at');
    }

    /** How many days the current phase has been the current one (remembered from the first day it was). */
    private function daysIn(string $phaseId): int
    {
        $s = self::settings();
        $since = isset($s['current']['since']) ? Carbon::parse($s['current']['since']) : null;
        if (($s['current']['id'] ?? null) !== $phaseId || $since === null) {
            // the first phase began with the first account; a later one begins now
            $first = $phaseId === (self::definition()[0]['id'] ?? null) ? DB::table('users')->min('created_at') : null;
            $since = $first !== null ? Carbon::parse($first, 'UTC') : Carbon::now();
            $s['current'] = ['id' => $phaseId, 'since' => $since->toIso8601String()];
            self::save($s);
        }

        return max(0, (int) $since->diffInDays(Carbon::now()));
    }

    private function measure(string $metric): ?float
    {
        $now = Carbon::now('UTC');
        $at = fn (Carbon $t) => $t->copy()->utc()->format('Y-m-d H:i:s.u');

        return match ($metric) {
            // phones that opened the app in the last 30 days
            'mau' => (float) DB::table('analytics_installs')->where('last_seen_at', '>=', $at($now->copy()->subDays(30)))->count(),
            // of the phones installed 7 to 37 days ago, how many came back a week or more after installing
            'd7_retention' => (function () use ($now, $at) {
                $rows = DB::table('analytics_installs')->whereBetween('first_seen_at', [$at($now->copy()->subDays(37)), $at($now->copy()->subDays(7))])
                    ->get(['first_seen_at', 'last_seen_at']);
                if ($rows->isEmpty()) {
                    return null;
                }
                $back = $rows->filter(fn ($r) => Carbon::parse($r->last_seen_at, 'UTC')->gte(Carbon::parse($r->first_seen_at, 'UTC')->addDays(7)))->count();

                return $back / $rows->count();
            })(),
            'books' => (float) Book::where('origin', 'CATALOG')->where('status', 'PUBLISHED')->count(),
            // episodes: chapters of published voices
            'podcast_episodes' => (float) DB::table('voice_chapters as c')->join('voice_works as w', 'w.id', '=', 'c.work_id')->where('w.status', 'PUBLISHED')->count(),
            // invited friends do not get gold yet, so there is nothing to measure: filled in by hand until they do
            'invited_post_gold_retention' => null,
            // members who paid and whose membership is running now
            'paid_active_subs' => (float) DB::table('premium_subscriptions')->where('source', 'PURCHASE')->whereNull('revoked_at')
                ->where('starts_at', '<=', $at($now))->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', $at($now)))
                ->get(['user_id', 'install_id'])->map(fn ($s) => $s->user_id ?? $s->install_id)->unique()->count(),
            // of the paid memberships that ended in the last 60 days, how many were followed by another purchase
            'monthly_renewal_rate' => (function () use ($now, $at) {
                $ended = DB::table('premium_subscriptions')->where('source', 'PURCHASE')->whereNull('revoked_at')->whereNotNull('ends_at')
                    ->whereBetween('ends_at', [$at($now->copy()->subDays(60)), $at($now)])->get();
                if ($ended->isEmpty()) {
                    return null;
                }
                $renewed = $ended->filter(fn ($s) => DB::table('premium_subscriptions')->where('source', 'PURCHASE')->where('id', '!=', $s->id)
                    ->where(fn ($q) => $s->user_id !== null ? $q->where('user_id', $s->user_id) : $q->where('install_id', $s->install_id))
                    ->where('created_at', '>', $s->created_at)
                    ->where('starts_at', '<=', Carbon::parse($s->ends_at, 'UTC')->addDays(7)->format('Y-m-d H:i:s.u'))->exists())->count();

                return $renewed / $ended->count();
            })(),
            'gold_creators' => (float) DB::table('voice_works')->where('status', 'PUBLISHED')->where('access', 'GOLD')->distinct()->count('creator_id'),
            'creator_payouts' => (float) DB::table('journal_entries')->where('kind', 'PAYOUT')->count(),
            // creators who added a chapter to a published voice in the last 30 days
            'active_creators' => (float) DB::table('voice_chapters as c')->join('voice_works as w', 'w.id', '=', 'c.work_id')
                ->where('w.status', 'PUBLISHED')->where('c.created_at', '>=', $at($now->copy()->subDays(30)))->distinct()->count('w.creator_id'),
            // the biggest creator's part of what creators earned in the last closed month (else this month so far)
            'top_creator_share' => (function () {
                $month = DB::table('settlements')->max('month');
                $amounts = $month !== null
                    ? DB::table('settlement_shares')->where('month', $month)->whereNotNull('creator_id')->groupBy('creator_id')->select(DB::raw('sum(amount) as total'))->pluck('total')->map(fn ($v) => (int) $v)->all()
                    : array_column($this->accounting->compute(Carbon::now(AccountingService::timezone())->format('Y-m'), Carbon::now())['creators'], 'amount');
                $total = array_sum($amounts);

                return $total > 0 ? max($amounts) / $total : null;
            })(),
            default => null,
        };
    }

    private static function settings(): array
    {
        try {
            $raw = DB::table('app_settings')->where('key', self::SETTINGS_KEY)->value('value');
        } catch (Throwable) {
            return [];
        }

        return is_string($raw) ? (json_decode($raw, true) ?: []) : [];
    }

    private static function save(array $settings): void
    {
        DB::table('app_settings')->updateOrInsert(['key' => self::SETTINGS_KEY], ['value' => json_encode($settings, JSON_UNESCAPED_UNICODE), 'updated_at' => Carbon::now()]);
    }
}
