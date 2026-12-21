<?php

namespace App\Services\Accounting;

use App\Services\AuditService;
use App\Services\Business\BusinessService;
use App\Support\ApiException;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Withdrawals: a creator asks for (part of) what Varagh owes them, to the bank account of their business profile; an
 * admin sends the money and marks it paid (which posts the payout in the books), or rejects it with a reason.
 * One request waits at a time, and it can never be more than the balance.
 */
class PayoutService
{
    public function __construct(
        private readonly AccountingService $accounts,
        private readonly BusinessService $business,
        private readonly AuditService $audit,
    ) {
    }

    public static function minimum(): int
    {
        return (int) config('varagh.accounting.min_payout', 1_000_000);
    }

    /** What the creator can still ask for: the balance minus a request that waits. */
    public function available(string $userId): int
    {
        return max(0, $this->accounts->balance($userId) - (int) DB::table('payout_requests')->where('user_id', $userId)->where('status', 'PENDING')->sum('amount'));
    }

    public function request(string $userId, int $amount): object
    {
        if (! $this->business->isEnabled($userId)) {
            throw ApiException::forbidden('BUSINESS_REQUIRED', 'Turn on business mode first');
        }
        $b = DB::table('business_profiles')->where('user_id', $userId)->first();
        if ($b->iban_last4 === null || $b->payout_name === '') {
            throw ApiException::invalid('NO_PAYOUT_ACCOUNT', 'Add your bank account (Sheba) first');
        }
        if (DB::table('payout_requests')->where('user_id', $userId)->where('status', 'PENDING')->exists()) {
            throw ApiException::conflict('REQUEST_PENDING', 'A withdrawal is already waiting');
        }
        if ($amount < self::minimum()) {
            throw ApiException::invalid('BELOW_MINIMUM', 'The minimum withdrawal is '.self::minimum().' rials');
        }
        if ($amount > $this->available($userId)) {
            throw ApiException::invalid('INVALID_AMOUNT', 'More than you have');
        }
        $id = (string) Str::uuid();
        DB::table('payout_requests')->insert([
            'id' => $id, 'user_id' => $userId, 'amount' => $amount, 'iban_last4' => $b->iban_last4, 'status' => 'PENDING',
            'created_at' => Carbon::now()->format('Y-m-d H:i:s.u'), 'updated_at' => Carbon::now()->format('Y-m-d H:i:s.u'),
        ]);
        $this->audit->user($userId, 'PAYOUT_REQUESTED', 'PayoutRequest', $id, "amount={$amount}");

        return DB::table('payout_requests')->where('id', $id)->first();
    }

    public function cancel(string $userId, string $id): void
    {
        $n = DB::table('payout_requests')->where('id', $id)->where('user_id', $userId)->where('status', 'PENDING')
            ->update(['status' => 'CANCELLED', 'updated_at' => Carbon::now()->format('Y-m-d H:i:s.u')]);
        if ($n === 0) {
            throw ApiException::notFound('REQUEST_NOT_FOUND', 'No waiting withdrawal');
        }
    }

    /** The admin sent the money: the books record the payout and the request is closed. */
    public function markPaid(string $adminId, string $id, ?string $note): void
    {
        DB::transaction(function () use ($adminId, $id, $note) {
            $r = DB::table('payout_requests')->where('id', $id)->lockForUpdate()->first();
            if ($r === null || $r->status !== 'PENDING') {
                throw ApiException::conflict('REQUEST_NOT_PENDING', 'This request is not waiting');
            }
            $entryId = $this->accounts->payout($adminId, $r->user_id, (int) $r->amount, $note, 'PayoutRequest', $r->id);
            DB::table('payout_requests')->where('id', $id)->update([
                'status' => 'PAID', 'note' => $note === null ? null : mb_substr($note, 0, 200), 'entry_id' => $entryId,
                'decided_by' => $adminId, 'decided_at' => Carbon::now()->format('Y-m-d H:i:s.u'), 'updated_at' => Carbon::now()->format('Y-m-d H:i:s.u'),
            ]);
        });
    }

    public function reject(string $adminId, string $id, string $reason): void
    {
        $n = DB::table('payout_requests')->where('id', $id)->where('status', 'PENDING')->update([
            'status' => 'REJECTED', 'note' => mb_substr(trim($reason), 0, 200), 'decided_by' => $adminId,
            'decided_at' => Carbon::now()->format('Y-m-d H:i:s.u'), 'updated_at' => Carbon::now()->format('Y-m-d H:i:s.u'),
        ]);
        if ($n === 0) {
            throw ApiException::conflict('REQUEST_NOT_PENDING', 'This request is not waiting');
        }
        $this->audit->admin($adminId, 'PAYOUT_REJECTED', 'PayoutRequest', $id, $reason);
    }

    /** A creator's withdrawals, newest first. */
    public function history(string $userId, int $limit = 50): array
    {
        return DB::table('payout_requests')->where('user_id', $userId)->orderByDesc('created_at')->limit($limit)->get()
            ->map(fn ($r) => [
                'id' => $r->id, 'amount' => (int) $r->amount, 'status' => $r->status, 'ibanLast4' => $r->iban_last4, 'note' => $r->note,
                'createdAt' => Carbon::parse($r->created_at, 'UTC'), 'decidedAt' => $r->decided_at === null ? null : Carbon::parse($r->decided_at, 'UTC'),
            ])->all();
    }

    /** Waiting requests for the panel, with the full account to send the money to. */
    public function pending(): array
    {
        $rows = DB::table('payout_requests')->where('status', 'PENDING')->orderBy('created_at')->get();
        $users = \App\Models\User::whereIn('id', $rows->pluck('user_id'))->get()->keyBy('id');
        $names = DB::table('business_profiles')->whereIn('user_id', $rows->pluck('user_id'))->pluck('payout_name', 'user_id');

        return $rows->map(fn ($r) => [
            'id' => $r->id, 'userId' => $r->user_id, 'amount' => (int) $r->amount, 'createdAt' => Carbon::parse($r->created_at, 'UTC'),
            'name' => ($u = $users->get($r->user_id)) ? ($u->display_name ?: $u->username) : '—',
            'payoutName' => $names[$r->user_id] ?? '', 'iban' => $this->business->iban($r->user_id),
            'balance' => $this->accounts->balance($r->user_id),
        ])->all();
    }
}
