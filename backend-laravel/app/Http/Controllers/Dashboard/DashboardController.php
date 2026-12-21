<?php

namespace App\Http\Controllers\Dashboard;

use App\Http\Controllers\Controller;
use App\Services\Accounting\PayoutService;
use App\Services\Business\BusinessService;
use App\Services\Business\CreatorDashboardService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * The creators' web dashboard («داشبورد سازنده»): earnings month by month, views and listeners with growth charts,
 * each recording, withdrawals, and the business profile. Signed in from the app with a one-time link.
 */
class DashboardController extends Controller
{
    public function __construct(
        private readonly BusinessService $business,
        private readonly CreatorDashboardService $numbers,
        private readonly PayoutService $payouts,
    ) {
    }

    /** The server's codes in the dashboard's own words. */
    public static function message(\App\Support\ApiException $e): string
    {
        return [
            'NO_PAYOUT_ACCOUNT' => 'اول شمارهٔ شبا و نام صاحب حساب را در «پروفایل کسب‌وکار» ثبت کنید.',
            'REQUEST_PENDING' => 'یک درخواست برداشت در انتظار دارید؛ صبر کنید تا انجام شود یا لغوش کنید.',
            'BELOW_MINIMUM' => 'کمترین مبلغ برداشت '.\App\Support\Fa::num(intdiv(PayoutService::minimum(), 10)).' تومان است.',
            'INVALID_AMOUNT' => 'این مبلغ از موجودی قابل برداشت شما بیشتر است.',
            'INVALID_IBAN' => 'شمارهٔ شبا درست نیست: IR و ۲۴ رقم.',
            'INVALID_NAME' => 'نام صاحب حساب را بنویسید.',
            'INVALID_WEBSITE' => 'آدرس وب‌سایت باید با https:// شروع شود.',
            'INVALID_HANDLE' => 'نام کاربری شبکهٔ اجتماعی را بدون فاصله بنویسید (مثلاً varagh_app).',
            'INVALID_EMAIL' => 'ایمیل تماس درست نیست.',
            'INVALID_CATEGORIES' => 'حداکثر پنج دسته انتخاب کنید.',
            'TOO_LONG' => 'یکی از متن‌ها از حد مجاز بلندتر است.',
            'REQUEST_NOT_FOUND' => 'درخواستی در انتظار نیست.',
        ][$e->errorCode] ?? $e->getMessage();
    }

    private function me(Request $request): \App\Models\User
    {
        return $request->attributes->get('creator');
    }

    public function loginPage(Request $request): View|RedirectResponse
    {
        if (is_string($request->session()->get('creator_id'))) {
            return redirect()->route('dashboard.home');
        }

        $google = collect((array) config('varagh.auth.oidc_providers'))->firstWhere('id', 'google');
        $nonce = null;
        if ($google !== null && config('varagh.auth.oidc_login_enabled')) {
            $nonce = \Illuminate\Support\Str::random(32);
            $request->session()->put('dashboard_google_nonce', $nonce);
        }

        return view('dashboard.login', [
            'googleClientId' => $nonce === null ? null : (($google['app_client_id'] ?? '') ?: ($google['client_ids'][0] ?? null)),
            'nonce' => $nonce,
        ]);
    }

    /** Google's button on the sign-in page sent its ID token (checked like the app's, with this page's nonce). */
    public function google(Request $request, \App\Services\Identity\OidcAuthService $oidc): RedirectResponse
    {
        $data = $request->validate(['credential' => ['required', 'string', 'max:4096']]);
        $nonce = (string) $request->session()->pull('dashboard_google_nonce', '');
        try {
            $user = $oidc->authenticate('google', $data['credential'], $nonce === '' ? 'missing' : $nonce);
        } catch (\App\Support\ApiException) {
            return redirect()->route('dashboard.login')->with('error', 'ورود با گوگل انجام نشد؛ دوباره امتحان کنید یا از اپ وارد شوید.');
        }
        $request->session()->regenerate();
        $request->session()->put('creator_id', $user->id);

        return redirect()->route('dashboard.home');
    }

    /** The app opened /dashboard/login/{token}: one use, ten minutes. */
    public function login(Request $request, string $token): RedirectResponse
    {
        $userId = $this->business->consumeDashboardToken($token);
        if ($userId === null) {
            return redirect()->route('dashboard.login')->with('error', 'این لینک کار نمی‌کند یا تمام شده؛ از اپ دوباره «داشبورد وب» را بزنید.');
        }
        $request->session()->regenerate();
        $request->session()->put('creator_id', $userId);

        return redirect()->route('dashboard.home');
    }

    public function logout(Request $request): RedirectResponse
    {
        $request->session()->forget('creator_id');
        $request->session()->regenerateToken();

        return redirect()->route('dashboard.login');
    }

    public function home(Request $request): View
    {
        $me = $this->me($request);

        return view('dashboard.home', [
            'me' => $me, 'business' => $this->business->get($me->id), 'o' => $this->numbers->overview($me->id),
        ]);
    }

    public function works(Request $request): View
    {
        $me = $this->me($request);

        return view('dashboard.works', ['me' => $me, 'business' => $this->business->get($me->id), 'works' => $this->numbers->works($me->id)]);
    }

    public function payouts(Request $request): View
    {
        $me = $this->me($request);

        return view('dashboard.payouts', [
            'me' => $me, 'business' => $this->business->get($me->id), 'o' => $this->numbers->overview($me->id),
            'history' => $this->payouts->history($me->id), 'minimum' => PayoutService::minimum(),
            'manualPayouts' => \Illuminate\Support\Facades\DB::table('creator_payout_receipts as r')
                ->join('journal_entries as e', 'e.id', '=', 'r.entry_id')->join('journal_lines as l', 'l.entry_id', '=', 'e.id')
                ->where('r.user_id', $me->id)->where('l.account', 'CREATOR_PAYABLE')->where('l.party_id', $me->id)
                ->orderByDesc('e.created_at')->get(['r.entry_id', 'r.reference', 'l.debit', 'e.created_at']),
        ]);
    }

    public function books(Request $request): View
    {
        $me = $this->me($request);

        return view('dashboard.books', [
            'me' => $me, 'business' => $this->business->get($me->id),
            'books' => \App\Models\Book::where('user_publisher_id', $me->id)->where('origin', 'CATALOG')
                ->where('status', 'PUBLISHED')->with('categories')->orderByDesc('published_at')->paginate(15),
            'categories' => \App\Models\Category::orderBy('sort_order')->orderBy('name_fa')->get(),
            'royalties' => app(\App\Services\Accounting\AccountingService::class)->readerBookRoyalties($me->id),
        ]);
    }

    public function updateBook(Request $request, string $id, \App\Services\Catalog\ReaderBookListing $listings): RedirectResponse
    {
        $listings->update($this->me($request)->id, $id, $request->validate(\App\Services\Catalog\ReaderBookListing::RULES));

        return redirect()->route('dashboard.books')->with('ok', 'اطلاعات کتاب به‌روز شد.');
    }

    public function payoutReceipt(Request $request, string $id): \Symfony\Component\HttpFoundation\BinaryFileResponse
    {
        $receipt = \Illuminate\Support\Facades\DB::table('creator_payout_receipts')
            ->where('entry_id', $id)->where('user_id', $this->me($request)->id)->first();
        abort_unless($receipt, 404);
        $path = app(\App\Services\Storage\StorageService::class)->path($receipt->storage_key);

        return response()->download($path, match ($receipt->content_type) {
            'application/pdf' => 'receipt.pdf', 'image/png' => 'receipt.png', default => 'receipt.jpg',
        }, ['Content-Type' => $receipt->content_type, 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }

    /** {amount} in toman (what creators think in); stored in rials. */
    public function requestPayout(Request $request): RedirectResponse
    {
        $data = $request->validate(['amount' => ['required', 'string', 'max:20']]);
        $toman = (int) preg_replace('/\D/', '', strtr($data['amount'], ['۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9']));
        $this->payouts->request($this->me($request)->id, $toman * 10);

        return back()->with('ok', 'درخواست برداشت ثبت شد؛ بعد از واریز، اینجا «پرداخت شد» می‌شود.');
    }

    public function cancelPayout(Request $request, string $id): RedirectResponse
    {
        $this->payouts->cancel($this->me($request)->id, $id);

        return back()->with('ok', 'درخواست لغو شد.');
    }

    public function profile(Request $request): View
    {
        $me = $this->me($request);

        return view('dashboard.profile', [
            'me' => $me, 'business' => $this->business->get($me->id), 'kinds' => BusinessService::KIND_NAMES,
            'categories' => \Illuminate\Support\Facades\DB::table('voice_categories')->orderBy('sort')->get(),
        ]);
    }

    public function saveProfile(Request $request): RedirectResponse
    {
        $me = $this->me($request);
        $in = $request->only(['kind', 'brandName', 'headline', 'about', 'city', 'website', 'instagram', 'telegram', 'youtube', 'contactEmail']);
        $in['categories'] = (array) $request->input('categories', []);
        $this->business->update($me->id, $in);
        if (trim((string) $request->input('iban')) !== '') {
            $this->business->setPayout($me->id, (string) $request->input('iban'), (string) $request->input('payoutName'));
        }

        return back()->with('ok', 'پروفایل ذخیره شد.');
    }
}
