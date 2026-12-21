<?php

namespace App\Http\Controllers\Panel;

use App\Http\Controllers\Controller;
use App\Services\Accounting\AccountingService;
use App\Services\Accounting\ListeningLedger;
use App\Services\Referral\ReferralService;
use App\Support\CurrentUser;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** «حسابداری و دعوت‌ها»: money in, the month's split between Varagh and creators, payouts, listening, invitations. */
class AccountingPanelController extends Controller
{
    public function __construct(
        private readonly AccountingService $accounts,
        private readonly ListeningLedger $ledger,
        private readonly ReferralService $referrals,
        private readonly \App\Services\Accounting\PayoutService $payouts,
    ) {
    }

    public function index(Request $request): View
    {
        $this->accounts->sync();
        $current = AccountingService::monthOf(Carbon::now());
        $month = (string) $request->query('month', $current);
        if (! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) {
            $month = $current;
        }
        $preview = $this->accounts->compute($month);

        return view('panel.accounting', [
            'month' => $month,
            'current' => $current,
            'months' => $this->accounts->months(),
            'preview' => $preview,
            'closed' => \Illuminate\Support\Facades\DB::table('settlements')->where('month', $month)->first(),
            'ended' => ! AccountingService::bounds($month)[1]->isFuture(),
            'balances' => $this->accounts->creatorBalances(),
            'trial' => $this->accounts->trialBalance(),
            'journal' => $this->accounts->journal(),
            'readerBookRoyalties' => $this->accounts->readerBookRoyalties(month: $month),
            'listening' => $this->ledger->overview($month),
            'leaders' => $this->referrals->leaders(),
            'requests' => $this->payouts->pending(),
            'share' => (int) config('varagh.accounting.creator_share_percent', 50),
            'rate' => (int) config('varagh.region.irr_per_usd'),
            'names' => \App\Models\User::whereIn('id', array_keys($preview['creators']))->get()
                ->mapWithKeys(fn ($u) => [$u->id => $u->display_name ?: $u->username])->all(),
        ]);
    }

    public function close(Request $request): RedirectResponse
    {
        $data = $request->validate(['month' => ['required', 'string', 'size:7']]);
        $r = $this->accounts->close($data['month'], CurrentUser::requireId());

        return redirect()->route('panel.accounting', ['month' => $data['month']])
            ->with('ok', 'ماه '.$data['month'].' بسته شد: '.number_format($r['recognized'] - $r['varagh']).' ریال به حساب سازندگان رفت.');
    }

    public function payout(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'userId' => ['required', 'uuid'], 'amount' => ['required', 'integer', 'min:1'],
            'note' => ['required', 'string', 'max:120'],
            'receipt' => ['required', 'file', 'mimes:pdf,png,jpg,jpeg', 'max:4096'],
        ]);
        $storage = app(\App\Services\Storage\StorageService::class);
        $file = $request->file('receipt');
        $staged = $storage->stage($file->getRealPath(), 4 * 1024 * 1024);
        $key = null;
        try {
            $key = $storage->commit($staged, 'payout');
            \Illuminate\Support\Facades\DB::transaction(function () use ($data, $file, $key) {
                \App\Models\User::whereKey($data['userId'])->lockForUpdate()->firstOrFail();
                if ((int) $data['amount'] > $this->payouts->available($data['userId'])) {
                    throw \App\Support\ApiException::invalid('INVALID_AMOUNT', 'مبلغ از ماندهٔ قابل پرداخت بیشتر است.');
                }
                $reference = trim($data['note']);
                $receipts = \Illuminate\Support\Facades\DB::table('creator_payout_receipts');
                if ($receipts->where('user_id', $data['userId'])->where('reference', $reference)->exists()) {
                    throw \Illuminate\Validation\ValidationException::withMessages(['note' => 'این شمارهٔ پیگیری قبلاً ثبت شده است.']);
                }
                $entry = $this->accounts->payout(CurrentUser::requireId(), $data['userId'], (int) $data['amount'], $reference);
                \Illuminate\Support\Facades\DB::table('creator_payout_receipts')->insert([
                    'entry_id' => $entry, 'user_id' => $data['userId'], 'reference' => $reference,
                    'storage_key' => $key, 'content_type' => $file->getMimeType(),
                ]);
            }, 3);
        } catch (\Throwable $error) {
            if ($key !== null) {
                $storage->delete($key);
            }
            throw $error;
        } finally {
            $storage->discard($staged);
        }

        return back()->with('ok', 'پرداخت ثبت شد.');
    }

    public function requestPaid(Request $request, string $id): RedirectResponse
    {
        $data = $request->validate(['note' => ['nullable', 'string', 'max:120']]);
        $this->payouts->markPaid(CurrentUser::requireId(), $id, $data['note'] ?? null);

        return back()->with('ok', 'واریز ثبت شد و سازنده در داشبوردش «پرداخت شد» می‌بیند.');
    }

    public function requestReject(Request $request, string $id): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:200']], ['reason.required' => 'دلیل رد را بنویسید.']);
        $this->payouts->reject(CurrentUser::requireId(), $id, $data['reason']);

        return back()->with('ok', 'درخواست رد شد.');
    }
}
