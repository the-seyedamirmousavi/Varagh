<?php

namespace App\Services\Accounting;

use App\Models\User;
use App\Services\AuditService;
use App\Support\LocalTime;
use App\Support\ApiException;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Varagh's books, in double entry and in rials (a dollar payment is converted at config varagh.region.irr_per_usd on
 * the day it is paid; the dollars are kept beside it). Accounts:
 *
 *  CASH_IRR, CASH_USD      money the gateways received (card in rials, crypto in dollars)
 *  DEFERRED_PREMIUM        gold memberships paid for but not yet lived: earned day by day over the membership
 *  REVENUE_PREMIUM         Varagh's part of the memberships
 *  REVENUE_BOOKS           book sales
 *  CREATOR_PAYABLE         what Varagh owes each creator (party_id), until it is paid out
 *
 * Closing a month ("user-centric" split): every paying gold member's money for the days of that month is divided
 * on its own: config varagh.accounting.creator_share_percent (40) goes to the creators of the gold recordings that
 * member listened to, by their minutes; the rest is Varagh's. Minutes on the store's books and audiobooks count for
 * Varagh. So a member who paid in dollars, whose money is worth more rials, weighs more, and nobody can earn more
 * from fake listeners than those listeners paid. Against fake members feeding one creator:
 *  - a member who used the app less than low_usage_minutes that month: the creators' part of their money goes to the
 *    common fund, shared by every creator by their gold minutes that month;
 *  - no creator gets more than max_creator_share_percent of one member's creators' part (the rest: the common fund).
 * In the first support_months months creators are paid, the creators' fund is at least support_min_fund: Varagh adds
 * what is missing (CREATOR_SUPPORT), by gold minutes, at most support_max_per_creator to each creator.
 * Every number comes from the panel's «مدل درآمد» page (App\Services\Settings\RevenueSettings).
 */
class AccountingService
{
    public const ACCOUNTS = [
        'CASH_IRR' => 'دریافتی کارت بانکی (ریال)',
        'CASH_USD' => 'دریافتی ارز دیجیتال (معادل ریالی)',
        'DEFERRED_PREMIUM' => 'پیش‌دریافت اشتراک طلایی',
        'REVENUE_PREMIUM' => 'سهم ورق از اشتراک',
        'REVENUE_BOOKS' => 'فروش کتاب',
        'CREATOR_PAYABLE' => 'طلب سازندگان',
        'CREATOR_SUPPORT' => 'حمایت ورق از سازندگان (هزینه)',
    ];

    /** A membership with no end is earned over this many days. */
    public const LIFETIME_DAYS = 365;

    public function __construct(private readonly AuditService $audit)
    {
    }

    public static function timezone(): string
    {
        return LocalTime::zone();
    }

    /** [rials, rate]: an amount in rials, or US cents converted at today's rate. */
    public static function rials(int $amount, string $currency): array
    {
        if (strtoupper($currency) !== 'USD') {
            return [$amount, null];
        }
        $rate = max(1, (int) config('varagh.region.irr_per_usd', 1_000_000));

        return [intdiv($amount * $rate, 100), $rate];
    }

    public static function monthOf(Carbon $at): string
    {
        return $at->copy()->setTimezone(self::timezone())->format('Y-m');
    }

    /** @return array{0: Carbon, 1: Carbon} the month's first moment and the next month's first moment (Tehran) */
    public static function bounds(string $month): array
    {
        if (! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) {
            throw ApiException::invalid('INVALID_MONTH', 'A month such as 2026-10');
        }
        $start = Carbon::parse($month.'-01 00:00:00', self::timezone());

        return [$start, $start->copy()->addMonthNoOverflow()];
    }

    // ---------------------------------------------------------------- posting

    /**
     * Posts a balanced entry once per ([$kind], [$refType], [$refId]). [$lines]: [account, party, debit, credit].
     * Returns the entry id, or null when it was posted before (or has nothing in it).
     */
    public function post(string $kind, string $memo, ?string $refType, ?string $refId, array $lines, Carbon $at, string $currency = 'IRR', ?int $original = null, ?int $rate = null, ?string $by = null): ?string
    {
        $lines = array_values(array_filter($lines, fn ($l) => $l[2] > 0 || $l[3] > 0));
        if ($lines === []) {
            return null;
        }
        $debit = array_sum(array_column($lines, 2));
        $credit = array_sum(array_column($lines, 3));
        if ($debit !== $credit) {
            throw new \LogicException("Unbalanced journal entry {$kind}: {$debit} != {$credit}");
        }

        return DB::transaction(function () use ($kind, $memo, $refType, $refId, $lines, $at, $currency, $original, $rate, $by) {
            $id = (string) Str::uuid();
            $added = DB::table('journal_entries')->insertOrIgnore([
                'id' => $id, 'occurred_at' => $at->format('Y-m-d H:i:s.u'), 'month' => self::monthOf($at), 'kind' => $kind,
                'memo' => mb_substr($memo, 0, 300), 'ref_type' => $refType, 'ref_id' => $refId, 'currency' => $currency,
                'original_amount' => $original, 'irr_per_usd' => $rate, 'created_by' => $by, 'created_at' => Carbon::now()->format('Y-m-d H:i:s.u'),
            ]);
            if ($added === 0) {
                return null;
            }
            DB::table('journal_lines')->insert(array_map(fn ($l) => [
                'id' => (string) Str::uuid(), 'entry_id' => $id, 'account' => $l[0], 'party_id' => $l[1], 'debit' => $l[2], 'credit' => $l[3],
            ], $lines));

            return $id;
        });
    }

    /** A gold membership was paid: the money waits in DEFERRED_PREMIUM until the months it covers are closed. */
    public function recordPremiumSale(object $order): void
    {
        [$irr, $rate] = self::rials((int) $order->amount, (string) $order->currency);
        $cash = strtoupper((string) $order->currency) === 'USD' ? 'CASH_USD' : 'CASH_IRR';
        $this->post('PREMIUM_SALE', 'اشتراک طلایی: '.$order->plan_name, 'PremiumOrder', $order->id,
            [[$cash, null, $irr, 0], ['DEFERRED_PREMIUM', null, 0, $irr]],
            Carbon::parse($order->paid_at ?? Carbon::now()), strtoupper((string) $order->currency), (int) $order->amount, $rate);
    }

    public function recordBookSale(object $order): void
    {
        if ((int) $order->amount <= 0) {
            return;
        }
        [$irr, $rate] = self::rials((int) $order->amount, (string) $order->currency);
        $cash = strtoupper((string) $order->currency) === 'USD' ? 'CASH_USD' : 'CASH_IRR';
        $book = DB::table('books')->where('id', $order->book_id)->first(['title', 'user_publisher_id']);
        $author = $book?->user_publisher_id;
        $royalty = $author === null ? 0 : intdiv($irr * 7, 10);
        $lines = [[$cash, null, $irr, 0], ['REVENUE_BOOKS', null, 0, $irr - $royalty]];
        if ($royalty > 0) {
            $lines[] = ['CREATOR_PAYABLE', $author, 0, $royalty];
        }
        $this->post('BOOK_SALE', 'فروش کتاب: '.($book?->title ?? ''), 'Order', $order->id, $lines,
            Carbon::parse($order->paid_at ?? Carbon::now()), strtoupper((string) $order->currency), (int) $order->amount, $rate);
    }

    /**
     * Brings the books up to date with payments recorded elsewhere: paid memberships and books not posted yet, and
     * refunded books (reversed at the amount they were posted for). Safe to run any time.
     */
    public function sync(): void
    {
        $posted = fn (string $kind, string $type) => DB::table('journal_entries')->where('kind', $kind)->where('ref_type', $type)->select('ref_id');
        DB::table('premium_orders')->where('status', 'PAID')->whereNotIn('id', $posted('PREMIUM_SALE', 'PremiumOrder'))
            ->orderBy('paid_at')->limit(1000)->get()->each(fn ($o) => $this->recordPremiumSale($o));
        DB::table('orders')->whereIn('status', ['PAID', 'REFUNDED', 'DISPUTED'])->where('amount', '>', 0)->whereNotNull('paid_at')
            ->whereNotIn('id', $posted('BOOK_SALE', 'Order'))->orderBy('paid_at')->limit(1000)->get()->each(fn ($o) => $this->recordBookSale($o));
        $refunded = DB::table('orders')->whereIn('status', ['REFUNDED', 'DISPUTED'])->whereNotIn('id', $posted('BOOK_REFUND', 'Order'))->limit(1000)->pluck('id');
        foreach ($refunded as $orderId) {
            $sale = DB::table('journal_entries')->where('kind', 'BOOK_SALE')->where('ref_type', 'Order')->where('ref_id', $orderId)->first();
            if ($sale === null) {
                continue;
            }
            $lines = DB::table('journal_lines')->where('entry_id', $sale->id)->get()
                ->map(fn ($l) => [$l->account, $l->party_id, (int) $l->credit, (int) $l->debit])->all(); // the same lines, reversed
            $this->post('BOOK_REFUND', 'بازگشت وجه: '.mb_substr($sale->memo, 11), 'Order', $orderId, $lines, Carbon::now(), $sale->currency, $sale->original_amount, $sale->irr_per_usd);
        }
    }

    // ---------------------------------------------------------------- the month's split

    /**
     * How [$month] splits: each paying member's money for those days, and who gets it ([$until]: only up to then, for
     * an estimate of a running month). Nothing is saved.
     *
     * [varagh] is Varagh's net part (after the support it added); [support] is that support.
     *
     * @return array{month: string, members: int, recognized: int, creators: array<string, array{amount: int, ms: int}>, varagh: int, support: int, common: int, paidMs: int, shares: list<array>}
     */
    public function compute(string $month, ?Carbon $until = null): array
    {
        [$from, $to] = self::bounds($month);
        if ($until !== null && $until->lt($to)) {
            $to = $until->copy()->max($from); // this month so far: an estimate, never saved
        }
        $percent = max(0, min(100, (int) config('varagh.accounting.creator_share_percent', 40)));
        $lowUsageMs = max(0, (int) config('varagh.accounting.low_usage_minutes', 30)) * 60_000;
        $capPercent = max(1, min(100, (int) config('varagh.accounting.max_creator_share_percent', 60)));
        $subs = DB::table('premium_subscriptions as s')->join('journal_entries as e', function ($j) {
            $j->on('e.ref_id', '=', 's.order_id')->where('e.kind', 'PREMIUM_SALE')->where('e.ref_type', 'PremiumOrder');
        })->where('s.source', 'PURCHASE')->where('s.starts_at', '<', $to->copy()->utc()->format('Y-m-d H:i:s.u'))
            ->select('s.*', 'e.id as entry_id')->get();
        $out = ['month' => $month, 'members' => 0, 'recognized' => 0, 'creators' => [], 'varagh' => 0, 'support' => 0, 'common' => 0, 'paidMs' => 0, 'shares' => []];
        $members = [];
        $common = 0; // the common fund: shared by every creator by their gold minutes this month
        $give = function (string $creatorId, int $amount, int $ms) use (&$out) {
            $out['creators'][$creatorId]['amount'] = ($out['creators'][$creatorId]['amount'] ?? 0) + $amount;
            $out['creators'][$creatorId]['ms'] = ($out['creators'][$creatorId]['ms'] ?? 0) + $ms;
        };
        foreach ($subs as $s) {
            $value = (int) DB::table('journal_lines')->where('entry_id', $s->entry_id)->where('account', 'DEFERRED_PREMIUM')->sum('credit');
            $start = Carbon::parse($s->starts_at, 'UTC');
            $end = $s->ends_at !== null ? Carbon::parse($s->ends_at, 'UTC') : $start->copy()->addDays(self::LIFETIME_DAYS);
            $stop = $s->revoked_at !== null ? Carbon::parse($s->revoked_at, 'UTC')->min($end) : $end;
            $total = max(1, $end->getTimestamp() - $start->getTimestamp());
            $earned = fn (Carbon $t) => intdiv($value * max(0, min($total, min($t->getTimestamp(), $stop->getTimestamp()) - $start->getTimestamp())), $total);
            $recognized = $earned($to) - $earned($from);
            if ($recognized <= 0) {
                continue;
            }
            // the minutes this member listened in the days of this month the membership covered
            $d0 = $start->max($from)->copy()->setTimezone(self::timezone())->format('Y-m-d');
            $d1 = $stop->min($to)->copy()->subSecond()->setTimezone(self::timezone())->format('Y-m-d');
            $minutes = DB::table('listening_minutes')->where('paid', true)->whereBetween('day', [$d0, $d1])
                ->where(function ($q) use ($s) {
                    if ($s->user_id !== null) {
                        $q->orWhere('user_id', $s->user_id);
                    }
                    if ($s->install_id !== null) {
                        $q->orWhere('install_id', $s->install_id);
                    }
                })->select('target_type', 'creator_id', 'target_id', DB::raw('sum(ms) as ms'))->groupBy('target_type', 'creator_id', 'target_id')->get();
            $all = (int) $minutes->sum('ms');
            $pool = intdiv($recognized * $percent, 100);
            $toCreators = 0;
            if ($lowUsageMs > 0 && $all < $lowUsageMs) {
                // too little use to say whose work it paid for: the creators' part goes to the common fund
                $common += $pool;
                $toCreators = $pool;
            } elseif ($all > 0) {
                // each creator's part of this member's minutes, at most the cap; above it, to the common fund
                $byCreator = [];
                foreach ($minutes as $m) {
                    if ($m->target_type === 'VOICE' && $m->creator_id !== null) {
                        $byCreator[$m->creator_id] = ($byCreator[$m->creator_id] ?? 0) + intdiv($pool * (int) $m->ms, $all);
                    }
                }
                $cap = intdiv($pool * $capPercent, 100);
                $scale = [];
                foreach ($byCreator as $creatorId => $amount) {
                    $scale[$creatorId] = $amount > $cap ? $cap / $amount : 1.0;
                }
                foreach ($minutes as $m) {
                    if ($m->target_type !== 'VOICE' || $m->creator_id === null) {
                        continue;
                    }
                    $full = intdiv($pool * (int) $m->ms, $all);
                    $amount = (int) floor($full * $scale[$m->creator_id]);
                    $common += $full - $amount;
                    $toCreators += $full;
                    $give($m->creator_id, $amount, (int) $m->ms);
                    $out['shares'][] = ['subscription_id' => $s->id, 'creator_id' => $m->creator_id, 'work_id' => $m->target_id, 'minutes_ms' => (int) $m->ms, 'amount' => $amount];
                }
            }
            $varagh = $recognized - $toCreators;
            $out['shares'][] = ['subscription_id' => $s->id, 'creator_id' => null, 'work_id' => null, 'minutes_ms' => $all - (int) $minutes->where('target_type', 'VOICE')->sum('ms'), 'amount' => $varagh];
            $out['recognized'] += $recognized;
            $out['varagh'] += $varagh;
            $out['paidMs'] += $all;
            $members[$s->user_id ?? $s->install_id] = true;
        }
        $out['members'] = count($members);

        // every creator's gold minutes this month (all members): how the common fund and the support are shared
        $creatorMs = DB::table('listening_minutes')->where('paid', true)->where('target_type', 'VOICE')->whereNotNull('creator_id')
            ->whereBetween('day', [$from->copy()->setTimezone(self::timezone())->format('Y-m-d'), $to->copy()->subSecond()->setTimezone(self::timezone())->format('Y-m-d')])
            ->select('creator_id', DB::raw('sum(ms) as ms'))->groupBy('creator_id')->pluck('ms', 'creator_id')->map(fn ($v) => (int) $v)->all();
        $totalMs = array_sum($creatorMs);
        if ($common > 0) {
            foreach ($totalMs > 0 ? $creatorMs : [] as $creatorId => $ms) {
                $amount = intdiv($common * $ms, $totalMs);
                $give((string) $creatorId, $amount, 0);
                $out['common'] += $amount;
                $out['shares'][] = ['subscription_id' => null, 'creator_id' => (string) $creatorId, 'work_id' => null, 'minutes_ms' => 0, 'amount' => $amount];
            }
            // no creator was listened to (nobody to share it with), or what rounding left: Varagh's
            $rest = $common - $out['common'];
            if ($rest > 0) {
                $out['varagh'] += $rest;
                $out['shares'][] = ['subscription_id' => null, 'creator_id' => null, 'work_id' => null, 'minutes_ms' => 0, 'amount' => $rest];
            }
        }

        // the first months: Varagh tops the creators' fund up to the minimum
        if ($totalMs > 0 && $this->supported($month)) {
            $fund = array_sum(array_column($out['creators'], 'amount'));
            $missing = max(0, (int) config('varagh.accounting.support_min_fund', 0) - $fund);
            $each = max(0, (int) config('varagh.accounting.support_max_per_creator', 0));
            foreach ($missing > 0 ? $creatorMs : [] as $creatorId => $ms) {
                $amount = min($each, intdiv($missing * $ms, $totalMs));
                if ($amount <= 0) {
                    continue;
                }
                $give((string) $creatorId, $amount, 0);
                $out['support'] += $amount;
                $out['shares'][] = ['subscription_id' => null, 'creator_id' => (string) $creatorId, 'work_id' => null, 'minutes_ms' => 0, 'amount' => $amount, 'support' => true];
            }
            $out['varagh'] -= $out['support'];
        }

        return $out;
    }

    /** Whether [$month] is one of the first months of support (counted from the first month that paid creators). */
    private function supported(string $month): bool
    {
        $months = (int) config('varagh.accounting.support_months', 0);
        if ($months <= 0) {
            return false;
        }
        $start = (string) config('varagh.accounting.support_start_month', '');
        if ($start === '') {
            $start = DB::table('settlements')->where('creators_total', '>', 0)->min('month') ?? $month;
        }
        [$a] = self::bounds($start);
        [$b] = self::bounds($month);
        $diff = ((int) $b->format('Y') - (int) $a->format('Y')) * 12 + (int) $b->format('n') - (int) $a->format('n');

        return $diff >= 0 && $diff < $months;
    }

    /** Closes a month that has ended: the split is saved and posted, once. */
    public function close(string $month, ?string $adminId = null): array
    {
        [, $to] = self::bounds($month);
        if ($to->isFuture()) {
            throw ApiException::conflict('MONTH_NOT_OVER', 'This month has not ended yet');
        }
        $this->sync();

        return DB::transaction(function () use ($month, $adminId, $to) {
            if (DB::table('settlements')->where('month', $month)->lockForUpdate()->exists()) {
                throw ApiException::conflict('MONTH_CLOSED', 'This month is already closed');
            }
            $r = $this->compute($month);
            // Varagh's support is an expense; its part of the memberships is what it kept before giving it
            $lines = [['DEFERRED_PREMIUM', null, $r['recognized'], 0], ['CREATOR_SUPPORT', null, $r['support'], 0], ['REVENUE_PREMIUM', null, 0, $r['varagh'] + $r['support']]];
            foreach ($r['creators'] as $creatorId => $c) {
                $lines[] = ['CREATOR_PAYABLE', $creatorId, 0, $c['amount']];
            }
            $entryId = $this->post('MONTH_CLOSE', 'بستن ماه '.$month.' (سهم ورق و سازندگان از اشتراک طلایی)', 'Settlement', $month, $lines,
                $to->copy()->subSecond(), by: $adminId);
            DB::table('settlements')->insert([
                'month' => $month, 'members' => $r['members'], 'recognized' => $r['recognized'], 'creators_total' => $r['recognized'] - $r['varagh'],
                'varagh_total' => $r['varagh'], 'paid_minutes' => intdiv($r['paidMs'], 60_000), 'entry_id' => $entryId, 'closed_by' => $adminId,
                'closed_at' => Carbon::now()->format('Y-m-d H:i:s.u'),
            ]);
            foreach (array_chunk($r['shares'], 500) as $chunk) {
                DB::table('settlement_shares')->insert(array_map(fn ($s) => array_diff_key($s, ['support' => 0]) + ['id' => (string) Str::uuid(), 'month' => $month], $chunk));
            }
            $adminId === null
                ? $this->audit->system('MONTH_CLOSED', 'Settlement', $month, "recognized={$r['recognized']} varagh={$r['varagh']}")
                : $this->audit->admin($adminId, 'MONTH_CLOSED', 'Settlement', $month, "recognized={$r['recognized']} varagh={$r['varagh']}");

            return $r;
        });
    }

    /** Closes every ended month (on settle_day of the next month) since the first payment. */
    public function closePastMonths(): void
    {
        $this->sync();
        $first = DB::table('premium_orders')->where('status', 'PAID')->min('paid_at');
        if ($first === null) {
            return;
        }
        // closed on settle_day of the next month (the phones' last listening reports are in by then)
        $grace = max(0, (int) config('varagh.accounting.settle_day', 5) - 1);
        $month = self::monthOf(Carbon::parse($first, 'UTC'));
        while (true) {
            [, $to] = self::bounds($month);
            if ($to->copy()->addDays($grace)->isFuture()) {
                return;
            }
            if (! DB::table('settlements')->where('month', $month)->exists()) {
                try {
                    $this->close($month);
                } catch (ApiException) {
                    // closed meanwhile
                }
            }
            $month = $to->format('Y-m');
        }
    }

    // ---------------------------------------------------------------- creators

    public function balance(string $creatorId): int
    {
        $row = DB::table('journal_lines')->where('account', 'CREATOR_PAYABLE')->where('party_id', $creatorId)
            ->selectRaw('coalesce(sum(credit), 0) - coalesce(sum(debit), 0) as b')->first();

        return (int) $row->b;
    }

    /** Pays a creator out of the bank account (the transfer itself happens outside; [$note] is its reference). */
    public function payout(string $adminId, string $creatorId, int $amount, ?string $note, string $refType = 'Payout', ?string $refId = null): ?string
    {
        return DB::transaction(function () use ($adminId, $creatorId, $amount, $note, $refType, $refId) {
            $user = User::whereKey($creatorId)->lockForUpdate()->first()
                ?? throw ApiException::notFound('USER_NOT_FOUND', 'Not found');
            if ($amount < 1 || $amount > $this->balance($creatorId)) {
                throw ApiException::invalid('INVALID_AMOUNT', 'The amount must be between 1 and what Varagh owes this creator');
            }
            $entryId = $this->post('PAYOUT', 'پرداخت به '.($user->display_name ?: $user->username).($note ? ' · '.$note : ''), $refType, $refId ?? (string) Str::uuid(),
                [['CREATOR_PAYABLE', $creatorId, $amount, 0], ['CASH_IRR', null, 0, $amount]], Carbon::now(), by: $adminId);
            $this->audit->admin($adminId, 'CREATOR_PAID', 'User', $creatorId, "amount={$amount}");

            return $entryId;
        }, 3);
    }

    /** What a creator sees: what Varagh owes them, what was paid, each closed month, and this month so far. */
    public function earnings(string $userId): array
    {
        $paidOut = (int) DB::table('journal_lines as l')->join('journal_entries as e', 'e.id', '=', 'l.entry_id')
            ->where('e.kind', 'PAYOUT')->where('l.account', 'CREATOR_PAYABLE')->where('l.party_id', $userId)->sum('l.debit');
        $months = DB::table('settlement_shares')->where('creator_id', $userId)
            ->select('month', DB::raw('sum(amount) as amount'), DB::raw('sum(minutes_ms) as ms'), DB::raw('count(distinct subscription_id) as members'))
            ->groupBy('month')->orderByDesc('month')->limit(24)->get();
        $current = self::monthOf(Carbon::now());
        $now = DB::table('listening_minutes')->where('creator_id', $userId)->where('month', $current)->where('target_type', 'VOICE')
            ->selectRaw('coalesce(sum(case when paid then ms else 0 end), 0) as paid_ms, coalesce(sum(ms), 0) as ms')
            ->selectRaw('count(distinct case when paid then reader end) as gold_listeners')->first();
        $money = fn (int $a) => ['amount' => $a, 'currency' => 'IRR'];

        return [
            'balance' => $money($this->balance($userId)),
            'paidOut' => $money($paidOut),
            'thisMonth' => [
                'month' => $current, 'goldMinutes' => intdiv((int) $now->paid_ms, 60_000), 'minutes' => intdiv((int) $now->ms, 60_000),
                'goldListeners' => (int) $now->gold_listeners,
            ],
            'months' => $months->map(fn ($m) => [
                'month' => $m->month, 'amount' => $money((int) $m->amount), 'goldMinutes' => intdiv((int) $m->ms, 60_000), 'goldListeners' => (int) $m->members,
            ])->all(),
        ];
    }

    // ---------------------------------------------------------------- the panel

    /** Month by month: money in (rials and dollars), what was earned from memberships and how it was split. */
    public function months(int $limit = 12): array
    {
        $in = DB::table('journal_entries as e')->join('journal_lines as l', 'l.entry_id', '=', 'e.id')
            ->whereIn('e.kind', ['PREMIUM_SALE', 'BOOK_SALE', 'BOOK_REFUND'])->whereIn('l.account', ['CASH_IRR', 'CASH_USD'])
            ->select('e.month', 'e.kind', 'e.currency', DB::raw('sum(l.debit) - sum(l.credit) as irr'), DB::raw('sum(e.original_amount) as original'), DB::raw('count(*) as n'))
            ->groupBy('e.month', 'e.kind', 'e.currency')->get();
        $closed = DB::table('settlements')->get()->keyBy('month');
        $months = $in->pluck('month')->merge($closed->keys())->push(self::monthOf(Carbon::now()))->unique()->sortDesc()->take($limit)->values();

        return $months->map(function ($m) use ($in, $closed) {
            $rows = $in->where('month', $m);
            $premium = $rows->where('kind', 'PREMIUM_SALE');
            $s = $closed->get($m);

            return [
                'month' => $m,
                'premiumIrr' => (int) $premium->where('currency', '!=', 'USD')->sum('irr'),
                'premiumUsdCents' => (int) $premium->where('currency', 'USD')->sum('original'),
                'premiumUsdIrr' => (int) $premium->where('currency', 'USD')->sum('irr'),
                'premiumCount' => (int) $premium->sum('n'),
                'books' => (int) $rows->whereIn('kind', ['BOOK_SALE', 'BOOK_REFUND'])->sum('irr'),
                'closed' => $s !== null,
                'recognized' => $s?->recognized, 'creators' => $s?->creators_total, 'varagh' => $s?->varagh_total,
                'members' => $s?->members, 'paidMinutes' => $s?->paid_minutes,
            ];
        })->all();
    }

    /** Each account's balance (debit minus credit; liabilities and revenue show negative). */
    public function trialBalance(): array
    {
        $rows = DB::table('journal_lines')->select('account', DB::raw('sum(debit) as d'), DB::raw('sum(credit) as c'))->groupBy('account')->get()->keyBy('account');

        return array_map(fn ($a) => ['account' => $a, 'name' => self::ACCOUNTS[$a], 'debit' => (int) ($rows[$a]->d ?? 0), 'credit' => (int) ($rows[$a]->c ?? 0)], array_keys(self::ACCOUNTS));
    }

    /** Creators Varagh owes, largest first. */
    public function creatorBalances(int $limit = 100): array
    {
        $rows = DB::table('journal_lines as l')->join('journal_entries as e', 'e.id', '=', 'l.entry_id')
            ->where('l.account', 'CREATOR_PAYABLE')->whereNotNull('l.party_id')
            ->select('l.party_id')
            ->selectRaw("SUM(CASE WHEN e.kind = 'PAYOUT' THEN 0 ELSE l.credit - l.debit END) AS earned")
            ->selectRaw("SUM(CASE WHEN e.kind = 'PAYOUT' THEN l.debit ELSE 0 END) AS paid")
            ->groupBy('l.party_id')->get()
            ->map(fn ($r) => ['userId' => $r->party_id, 'earned' => (int) $r->earned, 'paid' => (int) $r->paid, 'balance' => (int) $r->earned - (int) $r->paid])
            ->sortByDesc('balance')->take($limit)->values();
        $users = User::whereIn('id', $rows->pluck('userId'))->get()->keyBy('id');

        return $rows->map(fn ($r) => $r + ['name' => ($u = $users->get($r['userId'])) ? ($u->display_name ?: $u->username) : '—', 'username' => $u?->username])->all();
    }

    public function readerBookRoyalties(?string $userId = null, ?string $month = null): array
    {
        return DB::table('journal_entries as e')->join('journal_lines as l', 'l.entry_id', '=', 'e.id')
            ->whereIn('e.kind', ['BOOK_SALE', 'BOOK_REFUND'])->where('l.account', 'CREATOR_PAYABLE')
            ->when($userId !== null, fn ($q) => $q->where('l.party_id', $userId))
            ->when($month !== null, fn ($q) => $q->where('e.month', $month))
            ->join('orders as o', 'o.id', '=', 'e.ref_id')->join('books as b', 'b.id', '=', 'o.book_id')
            ->select('e.month', 'b.id', 'b.title', 'l.party_id')
            ->selectRaw("SUM(CASE WHEN e.kind = 'BOOK_SALE' THEN o.amount ELSE -o.amount END) AS gross")
            ->selectRaw('SUM(l.credit - l.debit) AS royalty')
            ->groupBy('e.month', 'b.id', 'b.title', 'l.party_id')
            ->orderByDesc('e.month')->orderBy('b.title')->orderBy('b.id')->limit(200)->get()->all();
    }

    public function journal(int $limit = 60): array
    {
        $entries = DB::table('journal_entries')->orderByDesc('occurred_at')->limit($limit)->get();
        $lines = DB::table('journal_lines')->whereIn('entry_id', $entries->pluck('id'))->get()->groupBy('entry_id');

        return $entries->map(fn ($e) => [
            'id' => $e->id, 'at' => Carbon::parse($e->occurred_at, 'UTC'), 'kind' => $e->kind, 'memo' => $e->memo,
            'currency' => $e->currency, 'original' => $e->original_amount === null ? null : (int) $e->original_amount,
            'lines' => ($lines->get($e->id) ?? collect())->map(fn ($l) => ['account' => $l->account, 'party' => $l->party_id, 'debit' => (int) $l->debit, 'credit' => (int) $l->credit])->all(),
        ])->all();
    }
}
