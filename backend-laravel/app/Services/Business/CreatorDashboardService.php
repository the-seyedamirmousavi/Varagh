<?php

namespace App\Services\Business;

use App\Services\Accounting\AccountingService;
use App\Services\Accounting\PayoutService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The numbers of a creator's web dashboard: what they earned month by month (closed months, and an estimate of the
 * running one), their views (minutes listened, and the gold minutes that pay), listeners, growth, each recording,
 * and their withdrawals. A creator's own listening never counts.
 */
class CreatorDashboardService
{
    public function __construct(private readonly AccountingService $accounts, private readonly PayoutService $payouts)
    {
    }

    /** Minutes, gold minutes, listeners and gold listeners of the creator's recordings, per [$group] (month or day). */
    private function views(string $userId, string $group, string $from, string $to): array
    {
        return DB::table('listening_minutes')->where('creator_id', $userId)->where('target_type', 'VOICE')->where('reader', '!=', 'u:'.$userId)
            ->whereBetween('day', [$from, $to])
            ->select($group.' as k', DB::raw('sum(ms) as ms'), DB::raw('sum(case when paid then ms else 0 end) as paid_ms'),
                DB::raw('count(distinct reader) as readers'), DB::raw('count(distinct case when paid then reader end) as gold_readers'))
            ->groupBy($group)->get()->keyBy('k')->map(fn ($r) => [
                'minutes' => intdiv((int) $r->ms, 60_000), 'goldMinutes' => intdiv((int) $r->paid_ms, 60_000),
                'listeners' => (int) $r->readers, 'goldListeners' => (int) $r->gold_readers,
            ])->all();
    }

    public function overview(string $userId): array
    {
        $tz = AccountingService::timezone();
        $now = Carbon::now()->setTimezone($tz);
        $current = $now->format('Y-m');
        $months = [];
        for ($i = 11; $i >= 0; $i--) {
            $months[] = $now->copy()->startOfMonth()->subMonthsNoOverflow($i)->format('Y-m');
        }
        $earned = DB::table('settlement_shares')->where('creator_id', $userId)->whereIn('month', $months)
            ->select('month', DB::raw('sum(amount) as amount'))->groupBy('month')->pluck('amount', 'month');
        $closed = DB::table('settlements')->whereIn('month', $months)->pluck('month')->flip();
        $estimate = (int) ($this->accounts->compute($current, Carbon::now())['creators'][$userId]['amount'] ?? 0);
        $monthly = $this->views($userId, 'month', $months[0].'-01', $now->format('Y-m-d'));
        $series = array_map(fn ($m) => [
            'month' => $m,
            'earned' => $m === $current && ! isset($closed[$m]) ? $estimate : (int) ($earned[$m] ?? 0),
            'estimate' => $m === $current && ! isset($closed[$m]),
        ] + ($monthly[$m] ?? ['minutes' => 0, 'goldMinutes' => 0, 'listeners' => 0, 'goldListeners' => 0]), $months);

        $days = [];
        for ($i = 29; $i >= 0; $i--) {
            $days[] = $now->copy()->subDays($i)->format('Y-m-d');
        }
        $daily = $this->views($userId, 'day', $days[0], $days[29]);
        $daySeries = array_map(fn ($d) => ['day' => $d] + ($daily[$d] ?? ['minutes' => 0, 'goldMinutes' => 0, 'listeners' => 0, 'goldListeners' => 0]), $days);

        $cur = end($series);
        $last = $series[10];
        $growth = fn (int $a, int $b) => $b > 0 ? (int) round(($a - $b) * 100 / $b) : null;
        $paidOut = (int) DB::table('payout_requests')->where('user_id', $userId)->where('status', 'PAID')->sum('amount');

        return [
            'month' => $current,
            'balance' => $this->accounts->balance($userId),
            'available' => $this->payouts->available($userId),
            'pending' => (int) DB::table('payout_requests')->where('user_id', $userId)->where('status', 'PENDING')->sum('amount'),
            'paidOut' => $paidOut + (int) DB::table('journal_lines as l')->join('journal_entries as e', 'e.id', '=', 'l.entry_id')
                ->where('e.kind', 'PAYOUT')->where('e.ref_type', '!=', 'PayoutRequest')->where('l.account', 'CREATOR_PAYABLE')->where('l.party_id', $userId)->sum('l.debit'),
            'lifetime' => (int) DB::table('settlement_shares')->where('creator_id', $userId)->sum('amount'),
            'estimate' => $estimate,
            'thisMonth' => $cur,
            'growth' => [
                'minutes' => $growth($cur['minutes'], $last['minutes']),
                'goldMinutes' => $growth($cur['goldMinutes'], $last['goldMinutes']),
                'listeners' => $growth($cur['listeners'], $last['listeners']),
            ],
            'months' => $series,
            'days' => $daySeries,
        ];
    }

    /** Each recording: listeners, rating, this month's and all-time minutes, and what it earned. */
    public function works(string $userId): array
    {
        $month = AccountingService::monthOf(Carbon::now());
        $rows = DB::table('voice_works')->where('creator_id', $userId)->orderByDesc('published_at')->get();
        $now = DB::table('listening_minutes')->where('creator_id', $userId)->where('month', $month)->where('reader', '!=', 'u:'.$userId)
            ->select('target_id', DB::raw('sum(ms) as ms'), DB::raw('sum(case when paid then ms else 0 end) as paid_ms'), DB::raw('count(distinct reader) as readers'))
            ->groupBy('target_id')->get()->keyBy('target_id');
        $allGold = DB::table('listening_minutes')->where('creator_id', $userId)->where('paid', true)
            ->select('target_id', DB::raw('sum(ms) as ms'))->groupBy('target_id')->pluck('ms', 'target_id');
        $earned = DB::table('settlement_shares')->where('creator_id', $userId)->select('work_id', DB::raw('sum(amount) as amount'))->groupBy('work_id')->pluck('amount', 'work_id');

        return $rows->map(fn ($w) => [
            'id' => $w->id, 'title' => $w->title, 'access' => $w->access, 'status' => $w->status, 'chapters' => (int) $w->chapter_count,
            'listeners' => (int) $w->listeners, 'completions' => (int) $w->completions,
            'rating' => $w->rating_count > 0 ? round($w->rating_sum / $w->rating_count, 1) : null, 'ratingCount' => (int) $w->rating_count,
            'minutesAll' => intdiv((int) $w->listened_ms, 60_000), 'goldMinutesAll' => intdiv((int) ($allGold[$w->id] ?? 0), 60_000),
            'minutesMonth' => intdiv((int) ($now[$w->id]->ms ?? 0), 60_000), 'goldMinutesMonth' => intdiv((int) ($now[$w->id]->paid_ms ?? 0), 60_000),
            'listenersMonth' => (int) ($now[$w->id]->readers ?? 0), 'earned' => (int) ($earned[$w->id] ?? 0),
        ])->all();
    }
}
