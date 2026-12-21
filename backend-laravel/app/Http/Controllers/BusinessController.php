<?php

namespace App\Http\Controllers;

use App\Services\Business\BusinessService;
use App\Support\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Business mode of the signed-in reader: switching it on, the business profile, the payout account, the dashboard link. */
class BusinessController extends Controller
{
    public function __construct(private readonly BusinessService $business)
    {
    }

    private function json(array $body): JsonResponse
    {
        return response()->json($body, 200, [], JSON_UNESCAPED_UNICODE);
    }

    public function show(): JsonResponse
    {
        return $this->json($this->business->get(CurrentUser::requireId()));
    }

    public function update(Request $request): JsonResponse
    {
        return $this->json($this->business->update(CurrentUser::requireId(), $request->only([
            'kind', 'brandName', 'headline', 'about', 'categories', 'city', 'website', 'instagram', 'telegram', 'youtube', 'contactEmail',
        ])));
    }

    /** {enabled} */
    public function enable(Request $request): JsonResponse
    {
        $data = $request->validate(['enabled' => ['required', 'boolean']]);

        return $this->json($this->business->setEnabled(CurrentUser::requireId(), (bool) $data['enabled']));
    }

    /** {iban, payoutName} */
    public function payout(Request $request): JsonResponse
    {
        $data = $request->validate(['iban' => ['required', 'string', 'max:40'], 'payoutName' => ['required', 'string', 'max:80']]);

        return $this->json($this->business->setPayout(CurrentUser::requireId(), $data['iban'], $data['payoutName']));
    }

    /** A one-time link that opens the web dashboard signed in. */
    public function dashboardLink(): JsonResponse
    {
        return $this->json($this->business->dashboardLink(CurrentUser::requireId()));
    }
}
