<?php

namespace App\Services\Accounting;

use App\Services\Commerce\PremiumService;
use App\Support\LocalTime;
use App\Services\Referral\ReferralService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Every reader's listening and reading, one row per day, reader and title (table listening_minutes). It is how Varagh
 * sees what people use, and the gold views: a minute a gold member reads or listens to gold content (a gold book or
 * audiobook of the store, which counts for Varagh, or a gold recording, which counts for its creator) is "paid", and
 * the month's split (AccountingService) follows those minutes.
 */
class ListeningLedger
{
    public function __construct(private readonly PremiumService $premium)
    {
    }

    /**
     * Adds [$ms] by this reader. [$kind] LISTEN or READ; [$targetType] VOICE (a recording, with its [$creatorId] and
     * whether it is [$goldWork]) or BOOK (the store). Never throws: counting must not break what is counted.
     */
    public function record(?string $userId, ?string $installId, string $kind, string $targetType, string $targetId, ?string $creatorId, bool $goldWork, int $ms, ?Carbon $at = null): void
    {
        if ($ms <= 0 || ($userId === null && $installId === null)) {
            return;
        }
        try {
            $local = ($at ?? Carbon::now())->copy()->setTimezone(LocalTime::zone());
            $gold = $this->premium->isActive($installId, $userId);
            // a gold view: a gold member's minute on gold content (a gold book or recording; never the creator's own)
            $paid = $gold && $goldWork && ($creatorId === null || $creatorId !== $userId);
            $key = [
                'day' => $local->format('Y-m-d'), 'reader' => $userId !== null ? 'u:'.$userId : 'i:'.$installId,
                'kind' => $kind, 'target_type' => $targetType, 'target_id' => $targetId, 'gold' => $gold,
            ];
            $now = Carbon::now()->format('Y-m-d H:i:s.u');
            DB::table('listening_minutes')->insertOrIgnore($key + [
                'id' => (string) Str::uuid(), 'month' => $local->format('Y-m'), 'user_id' => $userId, 'install_id' => $installId,
                'creator_id' => $creatorId, 'paid' => $paid, 'ms' => 0, 'created_at' => $now, 'updated_at' => $now,
            ]);
            DB::table('listening_minutes')->where($key)->update(['ms' => DB::raw('ms + '.$ms), 'updated_at' => $now]);
        } catch (Throwable $e) {
            report($e);

            return;
        }
        if ($userId !== null) {
            app(ReferralService::class)->onActivity($userId);
        }
    }

    /** Everything a reader listened to and read (milliseconds). */
    public static function totalMs(string $userId): int
    {
        return (int) DB::table('listening_minutes')->where('user_id', $userId)->sum('ms');
    }

    /** The panel's view of the month: minutes by kind, by gold and not, and the most listened titles. */
    public function overview(string $month): array
    {
        $rows = DB::table('listening_minutes')->where('month', $month)
            ->select('kind', 'target_type', 'gold', 'paid', DB::raw('sum(ms) as ms'), DB::raw('count(distinct reader) as readers'))
            ->groupBy('kind', 'target_type', 'gold', 'paid')->get();
        $sum = fn ($filter) => (int) round($rows->filter($filter)->sum('ms') / 60_000);
        $top = DB::table('listening_minutes')->where('month', $month)->where('kind', 'LISTEN')
            ->select('target_type', 'target_id', DB::raw('sum(ms) as ms'), DB::raw('sum(case when paid then ms else 0 end) as paid_ms'), DB::raw('count(distinct reader) as readers'))
            ->groupBy('target_type', 'target_id')->orderByDesc('paid_ms')->orderByDesc('ms')->limit(15)->get();
        $voiceTitles = DB::table('voice_works')->whereIn('id', $top->where('target_type', 'VOICE')->pluck('target_id'))->pluck('title', 'id');
        $bookTitles = DB::table('books')->whereIn('id', $top->where('target_type', 'BOOK')->pluck('target_id'))->pluck('title', 'id');

        return [
            'listenMinutes' => $sum(fn ($r) => $r->kind === 'LISTEN'),
            'readMinutes' => $sum(fn ($r) => $r->kind === 'READ'),
            'goldMinutes' => $sum(fn ($r) => (bool) $r->gold),
            'paidMinutes' => $sum(fn ($r) => (bool) $r->paid),
            'readers' => (int) DB::table('listening_minutes')->where('month', $month)->distinct()->count('reader'),
            'goldReaders' => (int) DB::table('listening_minutes')->where('month', $month)->where('gold', true)->distinct()->count('reader'),
            'top' => $top->map(fn ($t) => [
                'type' => $t->target_type,
                'title' => ($t->target_type === 'VOICE' ? $voiceTitles : $bookTitles)->get($t->target_id) ?? '—',
                'minutes' => (int) round($t->ms / 60_000), 'paidMinutes' => (int) round($t->paid_ms / 60_000), 'readers' => (int) $t->readers,
            ])->all(),
        ];
    }
}
