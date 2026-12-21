<?php

namespace App\Http\Controllers;

use App\Services\Accounting\AccountingService;
use App\Services\Referral\ReferralService;
use App\Support\CurrentInstall;
use App\Support\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The signed-in reader's invitations («دوستانت را بیاور») and, for creators, what their recordings earned. */
class ReferralController extends Controller
{
    public function __construct(private readonly ReferralService $referrals, private readonly AccountingService $accounts)
    {
    }

    public function show(): JsonResponse
    {
        return response()->json($this->referrals->state(CurrentUser::requireId()), 200, [], JSON_UNESCAPED_UNICODE);
    }

    /** {code} */
    public function redeem(Request $request): JsonResponse
    {
        $data = $request->validate(['code' => ['required', 'string', 'max:20']]);

        return response()->json($this->referrals->redeem(CurrentUser::requireId(), $data['code'], CurrentInstall::id()), 200, [], JSON_UNESCAPED_UNICODE);
    }

    public function earnings(): JsonResponse
    {
        return response()->json($this->accounts->earnings(CurrentUser::requireId()));
    }
}
