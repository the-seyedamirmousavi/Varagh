<?php

namespace App\Http\Controllers\Panel;

use App\Http\Controllers\Controller;
use App\Services\Commerce\Payment\PaymentProvider;
use App\Services\Commerce\Payment\PaymentProviders;
use App\Services\Commerce\PremiumService;
use App\Services\Settings\AppSettings;
use App\Services\Sms\SmsGateway;
use App\Support\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * «ورود و پرداخت»: how readers sign in to the app and which ways of paying it offers. The app hides whatever is off
 * (it follows GET /v1/config and GET /v1/premium), and the page says when a choice cannot work yet because the
 * server lacks something (an SMS gateway, Google's client id, a payment gateway).
 */
class AppSettingsPanelController extends Controller
{
    public function __construct(private readonly PremiumService $premium, private readonly PaymentProviders $providers)
    {
    }

    public function index(): View
    {
        $stored = AppSettings::stored();
        $smsReady = SmsGateway::ready((array) config('varagh.auth.sms'));
        $google = collect((array) config('varagh.auth.oidc_providers'))->first(fn ($p) => str_contains((string) ($p['issuer'] ?? ''), 'accounts.google.com'));

        return view('panel.app-settings', [
            'loginMode' => $stored['login_mode'] ?? AppSettings::loginMode(),
            'passwordLogin' => (bool) ($stored['password_login'] ?? config('varagh.auth.password_login_enabled')),
            'payCard' => PremiumService::cardEnabled() && (bool) config('varagh.premium.purchase_enabled'),
            'payCrypto' => PremiumService::cryptoVisible() && (bool) config('varagh.premium.purchase_enabled'),
            'smsReady' => $smsReady,
            'googleReady' => $google !== null && ! empty($google['client_ids']),
            'cardGateway' => $this->providers->forMethod(PaymentProvider::CARD)?->id(),
            'cryptoGateway' => $this->providers->forMethod(PaymentProvider::CRYPTO)?->id(),
            'sep' => $stored['sep'] ?? [],
            // what the app is told right now
            'live' => [
                'google' => (bool) config('varagh.auth.oidc_login_enabled'),
                'phone' => (bool) config('varagh.auth.phone_login_enabled'),
                'password' => (bool) config('varagh.auth.password_login_enabled'),
                'methods' => $this->premium->paymentMethods(),
            ],
            'termsFa' => $stored['terms_fa'] ?? '',
            'termsEn' => $stored['terms_en'] ?? '',
            'saved' => $stored !== [],
        ]);
    }

    public function save(Request $request): RedirectResponse
    {
        $data = $request->validate(['loginMode' => ['required', Rule::in([AppSettings::GOOGLE, AppSettings::PHONE, AppSettings::BOTH])]],
            ['loginMode.required' => 'یک روش ورود را انتخاب کنید.']);
        $terms = $request->validate(['termsFa' => ['nullable', 'string', 'max:6000'], 'termsEn' => ['nullable', 'string', 'max:6000']]);
        if ($request->boolean('sepForm')) {
            $sep = $request->validate([
                'sepEnabled' => ['nullable', 'boolean'],
                'sepTerminal' => [Rule::requiredIf($request->boolean('sepEnabled')), 'nullable', 'integer', 'between:1,2147483647'],
                'sepExpiry' => ['required', 'integer', 'between:20,3600'],
            ], [
                'sepTerminal.required' => 'برای فعال کردن سپ، شمارهٔ ترمینال را وارد کنید.',
            ]);
            AppSettings::saveSep(CurrentUser::requireId(), $request->boolean('sepEnabled'),
                isset($sep['sepTerminal']) ? (int) $sep['sepTerminal'] : null, (int) $sep['sepExpiry']);
        }
        if ($request->hasAny(['termsFa', 'termsEn'])) {
            AppSettings::saveTerms(CurrentUser::requireId(), $terms['termsFa'] ?? '', $terms['termsEn'] ?? '');
        }
        AppSettings::save(CurrentUser::requireId(), $data['loginMode'], $request->boolean('passwordLogin'), $request->boolean('payCard'), $request->boolean('payCrypto'));

        return back()->with('ok', 'ذخیره شد. اپ از همین حالا فقط روش‌های روشن را نشان می‌دهد (گوشی‌هایی که اپ باز است، تا چند دقیقهٔ دیگر).');
    }
}
