<?php

namespace App\Http\Controllers\Panel;

use App\Http\Controllers\Controller;
use App\Services\Commerce\PremiumService;
use App\Services\Referral\ReferralService;
use App\Services\Settings\RevenueSettings;
use App\Support\ApiException;
use App\Support\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * «مدل درآمد»: every number of the money side in one page — the plans' prices by stage, how a member's money is
 * split, the support for creators, payouts, free gold for invitations and the conditions for gold content. Saved
 * values are in force at once (RevenueSettings lays them over the configuration on every request).
 */
class RevenuePanelController extends Controller
{
    public function __construct(private readonly PremiumService $premium, private readonly ReferralService $referrals)
    {
    }

    public function index(): View
    {
        $stage = (string) config('varagh.premium.price_stage', '');

        return view('panel.revenue', [
            'groups' => RevenueSettings::GROUPS,
            'values' => RevenueSettings::formValues(),
            'stages' => RevenueSettings::stages(),
            'stage' => $stage,
            'plans' => $this->premium->plans(includeInactive: true),
            'paidMembers' => $this->premium->paidMembers(),
            'paidMode' => $this->referrals->paidMode(),
            'saved' => RevenueSettings::stored() !== [],
        ]);
    }

    public function save(Request $request): RedirectResponse
    {
        try {
            RevenueSettings::save(CurrentUser::requireId(), $request->except('_token'));
        } catch (ApiException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        }

        return back()->with('ok', 'ذخیره شد و از همین حالا به کار می‌رود.');
    }

    public function prices(Request $request): RedirectResponse
    {
        try {
            RevenueSettings::savePrices(CurrentUser::requireId(), (string) $request->input('stage'), (array) $request->input('prices', []));
        } catch (ApiException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        }

        return back()->with('ok', 'قیمت پلن‌ها عوض شد. خریداران قبلی اگر به‌موقع تمدید کنند همان قیمت خودشان را می‌دهند.');
    }
}
