<?php

namespace App\Services\Referral;

use App\Models\User;
use App\Services\Accounting\ListeningLedger;
use App\Services\AuditService;
use App\Services\Commerce\PremiumService;
use App\Support\ApiException;
use App\Support\PublicUrls;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * «دوستانت را بیاور»: every reader has a code (and a link, /i/{code}). A friend who signs up enters it within a few
 * days of making their account and gets a few welcome days of gold; once that friend has read or listened for a
 * little while on more than one day (so an empty account does not count), the invitation counts. Every [every] that
 * count give the inviter [reward_days] of gold, up to [max_reward_days] in the life of the account. Once Varagh has
 * [paid_after_members] paying members, a friend counts only when they buy a membership ([paid_reward_days]).
 * Every number is in config varagh.referral, changed from the panel's «مدل درآمد» page.
 *
 * Against farming: one invitation per account, never your own code, only new accounts, and only one invited account
 * per phone (a second account made on the same installation does not count).
 */
class ReferralService
{
    private const ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789'; // no 0/O, 1/I

    public function __construct(
        private readonly PremiumService $premium,
        private readonly AuditService $audit,
    ) {
    }

    public static function every(): int
    {
        return max(1, (int) config('varagh.referral.every', 10));
    }

    public function code(string $userId): string
    {
        $code = DB::table('referral_codes')->where('user_id', $userId)->value('code');
        for ($i = 0; $code === null && $i < 8; $i++) {
            $try = '';
            for ($j = 0; $j < 6; $j++) {
                $try .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
            }
            try {
                DB::table('referral_codes')->insert(['user_id' => $userId, 'code' => $try, 'created_at' => Carbon::now()->format('Y-m-d H:i:s.u')]);
                $code = $try;
            } catch (QueryException) {
                $code = DB::table('referral_codes')->where('user_id', $userId)->value('code'); // a race, or the code was taken
            }
        }

        return $code ?? throw new \RuntimeException('Could not make a referral code');
    }

    public static function link(string $code): string
    {
        return PublicUrls::base().'/i/'.$code;
    }

    /** The reader's invitations: code, link, progress to the next reward, and whether they may still enter a code. */
    public function state(string $userId): array
    {
        $code = $this->code($userId);
        $counts = DB::table('referrals')->where('inviter_id', $userId)->select('status', DB::raw('count(*) as n'))->groupBy('status')->pluck('n', 'status');
        $qualified = (int) ($counts['QUALIFIED'] ?? 0);
        $mine = DB::table('referrals')->where('invitee_id', $userId)->first();
        $inviter = $mine === null ? null : User::find($mine->inviter_id);

        return [
            'code' => $code,
            'link' => self::link($code),
            'every' => self::every(),
            'rewardDays' => $this->paidMode() ? (int) config('varagh.referral.paid_reward_days', 30) : (int) config('varagh.referral.reward_days', 7),
            'inviteeDays' => (int) config('varagh.referral.invitee_days', 0),
            'minDays' => (int) config('varagh.referral.min_days', 1),
            'whenFriendBuys' => $this->paidMode(),
            'maxRewardDays' => (int) config('varagh.referral.max_reward_days', 0) ?: null,
            'rewardDaysGiven' => $this->given($userId),
            'qualified' => $qualified,
            'pending' => (int) ($counts['PENDING'] ?? 0),
            'progress' => $qualified % self::every(),
            'rewards' => (int) DB::table('referral_rewards')->where('inviter_id', $userId)->count(),
            'minMinutes' => (int) config('varagh.referral.min_minutes', 10),
            'invitedBy' => $inviter === null ? null : ($inviter->display_name ?: $inviter->username),
            'canRedeem' => $mine === null && $this->isNew($userId),
        ];
    }

    private function isNew(string $userId): bool
    {
        $created = User::whereKey($userId)->value('created_at');

        return $created !== null && Carbon::parse($created)->isAfter(Carbon::now()->subDays((int) config('varagh.referral.redeem_within_days', 7)));
    }

    /** The invited reader enters their friend's code. */
    public function redeem(string $userId, string $code, ?string $installId): array
    {
        $code = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $code));
        $inviterId = $code === '' ? null : DB::table('referral_codes')->where('code', $code)->value('user_id');
        if ($inviterId === null) {
            throw ApiException::notFound('CODE_NOT_FOUND', 'No reader has this code');
        }
        if ($inviterId === $userId) {
            throw ApiException::invalid('OWN_CODE', 'This is your own code');
        }
        if (DB::table('referrals')->where('invitee_id', $userId)->exists()) {
            throw ApiException::conflict('ALREADY_INVITED', 'You already entered a code');
        }
        if (! $this->isNew($userId)) {
            throw ApiException::forbidden('TOO_LATE', 'Codes are for new accounts');
        }
        $sameDevice = $installId !== null && DB::table('referrals')->where('install_id', $installId)->exists();
        try {
            DB::table('referrals')->insert([
                'id' => (string) Str::uuid(), 'inviter_id' => $inviterId, 'invitee_id' => $userId, 'install_id' => $installId,
                'status' => $sameDevice ? 'REJECTED' : 'PENDING', 'reject_reason' => $sameDevice ? 'SAME_DEVICE' : null,
                'created_at' => Carbon::now()->format('Y-m-d H:i:s.u'), 'updated_at' => Carbon::now()->format('Y-m-d H:i:s.u'),
            ]);
        } catch (QueryException) {
            throw ApiException::conflict('ALREADY_INVITED', 'You already entered a code');
        }
        $this->audit->user($userId, 'REFERRAL_REDEEMED', 'User', $inviterId, $sameDevice ? 'rejected: same device' : null);
        $welcome = (int) config('varagh.referral.invitee_days', 0);
        if (! $sameDevice && $welcome > 0) {
            // the friend's welcome gold, once
            $sub = $this->premium->giveReferralReward($userId, $welcome, 'هدیهٔ خوش‌آمد دعوت');
            DB::table('referrals')->where('invitee_id', $userId)->whereNull('welcome_subscription_id')->update(['welcome_subscription_id' => $sub->id]);
        }
        $this->onActivity($userId); // they may have read already

        return $this->state($userId);
    }

    /** After the invited reader reads or listens: does the invitation count now? Never throws. */
    public function onActivity(string $userId): void
    {
        try {
            if ($this->paidMode()) {
                return; // a friend counts when they buy (onPurchase)
            }
            $ref = DB::table('referrals')->where('invitee_id', $userId)->where('status', 'PENDING')->first();
            if ($ref === null || ListeningLedger::totalMs($userId) < (int) config('varagh.referral.min_minutes', 10) * 60_000) {
                return;
            }
            $days = (int) DB::table('listening_minutes')->where('user_id', $userId)->where('ms', '>', 0)->distinct()->count('day');
            if ($days < max(1, (int) config('varagh.referral.min_days', 1))) {
                return;
            }
            $this->qualify($ref, (int) config('varagh.referral.reward_days', 7));
        } catch (Throwable $e) {
            report($e);
        }
    }

    /** The invited reader bought a membership: once Varagh has enough paying members, this is what counts. Never throws. */
    public function onPurchase(string $userId): void
    {
        try {
            $ref = DB::table('referrals')->where('invitee_id', $userId)->where('status', 'PENDING')->first();
            if ($ref !== null && $this->paidMode()) {
                $this->qualify($ref, (int) config('varagh.referral.paid_reward_days', 30));
            }
        } catch (Throwable $e) {
            report($e);
        }
    }

    /** Whether a friend counts only when they buy (Varagh has paid_after_members paying members). */
    public function paidMode(): bool
    {
        $after = (int) config('varagh.referral.paid_after_members', 0);

        return $after > 0 && $this->premium->paidMembers() >= $after;
    }

    private function qualify(object $ref, int $days): void
    {
        $changed = DB::table('referrals')->where('id', $ref->id)->where('status', 'PENDING')
            ->update(['status' => 'QUALIFIED', 'qualified_at' => Carbon::now()->format('Y-m-d H:i:s.u'), 'updated_at' => Carbon::now()->format('Y-m-d H:i:s.u')]);
        if ($changed > 0) {
            $this->reward($ref->inviter_id, $days);
        }
    }

    /** The days of gold this inviter has had from invitations. */
    private function given(string $inviterId): int
    {
        return (int) DB::table('referral_rewards')->where('inviter_id', $inviterId)
            ->sum(DB::raw('coalesce(days, '.(int) config('varagh.referral.reward_days', 7).')'));
    }

    /** Gives every reward the inviter has reached and not had yet (each batch once), up to the lifetime limit. */
    private function reward(string $inviterId, int $days): void
    {
        $qualified = DB::table('referrals')->where('inviter_id', $inviterId)->where('status', 'QUALIFIED')->count();
        $limit = (int) config('varagh.referral.max_reward_days', 0);
        for ($batch = 1; $batch <= intdiv($qualified, self::every()); $batch++) {
            if (DB::table('referral_rewards')->where('inviter_id', $inviterId)->where('batch', $batch)->exists()) {
                continue;
            }
            $give = $limit > 0 ? min($days, $limit - $this->given($inviterId)) : $days;
            if ($give <= 0) {
                return; // the lifetime limit is reached
            }
            DB::transaction(function () use ($inviterId, $batch, $give) {
                $sub = $this->premium->giveReferralReward($inviterId, $give, self::every().' دوست دعوت‌شده (دستهٔ '.$batch.')');
                DB::table('referral_rewards')->insert([
                    'id' => (string) Str::uuid(), 'inviter_id' => $inviterId, 'batch' => $batch, 'subscription_id' => $sub->id, 'days' => $give,
                    'created_at' => Carbon::now()->format('Y-m-d H:i:s.u'),
                ]); // a race inserts the same batch twice: the unique key rolls the second back, with its subscription
                $this->audit->system('REFERRAL_REWARD', 'User', $inviterId, "batch={$batch} days={$give}");
            });
        }
    }

    /** The panel: the readers who brought the most friends. */
    public function leaders(int $limit = 20): array
    {
        $rows = DB::table('referrals')->select('inviter_id', DB::raw("sum(case when status = 'QUALIFIED' then 1 else 0 end) as qualified"),
            DB::raw("sum(case when status = 'PENDING' then 1 else 0 end) as pending"), DB::raw("sum(case when status = 'REJECTED' then 1 else 0 end) as rejected"))
            ->groupBy('inviter_id')->orderByDesc('qualified')->limit($limit)->get();
        $users = User::whereIn('id', $rows->pluck('inviter_id'))->get()->keyBy('id');
        $rewards = DB::table('referral_rewards')->whereIn('inviter_id', $rows->pluck('inviter_id'))->select('inviter_id', DB::raw('count(*) as n'))->groupBy('inviter_id')->pluck('n', 'inviter_id');

        return $rows->map(fn ($r) => [
            'userId' => $r->inviter_id, 'name' => ($u = $users->get($r->inviter_id)) ? ($u->display_name ?: $u->username) : '—',
            'qualified' => (int) $r->qualified, 'pending' => (int) $r->pending, 'rejected' => (int) $r->rejected, 'rewards' => (int) ($rewards[$r->inviter_id] ?? 0),
        ])->all();
    }
}
