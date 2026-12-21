<?php

namespace App\Http\Controllers;

use App\Services\Commerce\PremiumService;
use App\Support\CurrentInstall;
use App\Support\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The gold membership for the app: status and buying a plan (bank card or crypto). The reader is the installation of
 * the app (X-Install-Id), or their account when signed in. Admins grant it in the panel.
 */
class PremiumController extends Controller
{
    public function __construct(private readonly PremiumService $premium)
    {
    }

    /** GET /v1/premium: this reader's membership and what can be bought. */
    public function show(): JsonResponse
    {
        return response()->json([
            'status' => $this->premium->statusDto(CurrentInstall::id(), CurrentUser::id()),
            'plans' => $this->premium->plans(userId: CurrentUser::id()),
            'purchaseEnabled' => $this->premium->purchaseEnabled(),
            'methods' => $this->premium->paymentMethods(),
        ], 200, [], JSON_UNESCAPED_UNICODE);
    }

    /** POST /v1/premium/purchase {planId, method: CARD|CRYPTO}: where to pay. */
    public function purchase(Request $request): JsonResponse
    {
        $data = $request->validate(['planId' => ['required', 'string'], 'method' => ['nullable', 'string', 'in:CARD,CRYPTO,card,crypto']]);

        return response()->json($this->premium->startPurchase(CurrentInstall::id(), CurrentUser::id(), $data['planId'], $data['method'] ?? 'CARD'));
    }

    /** The gateway's return address: verified server-side, then a page that opens the app. */
    public function callback(Request $request, string $provider): Response
    {
        $result = $this->premium->handleCallback($provider, $request->query());
        return $this->paymentResult($result);
    }

    public function sepReturn(Request $request): Response
    {
        $result = $this->premium->handleSepCallback($request->post());
        if ($result['status'] !== 'UNKNOWN') {
            return $this->paymentResult($result);
        }
        $result = app(\App\Services\Commerce\Payment\PaymentService::class)->handleSepCallback($request->post());
        $url = config('varagh.payment.app_return_url').'?status='.strtolower($result['status'])
            .($result['orderId'] ? '&order='.$result['orderId'] : '');

        return response(PaymentCallbackController::resultPage($result['status'], $url), 200, [
            'Content-Type' => 'text/html; charset=UTF-8', 'Cache-Control' => 'no-store', 'Referrer-Policy' => 'no-referrer',
        ]);
    }

    public function sepStart(): Response
    {
        $gateway = \App\Services\Commerce\Payment\SepGateway::CHECKOUT;
        $nonce = bin2hex(random_bytes(16));
        return response(<<<HTML
            <!doctype html><html lang="fa" dir="rtl"><meta charset="utf-8">
            <meta name="viewport" content="width=device-width, initial-scale=1">
            <title>پرداخت اشتراک ورق</title>
            <form id="sep" method="post" action="$gateway">
                <input type="hidden" name="Token">
                <button type="submit" disabled>ادامه به درگاه سامان</button>
            </form>
            <script nonce="$nonce">
                const token = location.hash.slice(1);
                if (/^[A-Za-z0-9_-]{16,128}$/.test(token)) {
                    const form = document.getElementById('sep');
                    form.elements.Token.value = token;
                    form.querySelector('button').disabled = false;
                    form.submit();
                }
            </script>
            </html>
            HTML, 200, [
            'Content-Type' => 'text/html; charset=UTF-8',
            'Cache-Control' => 'no-store',
            'Referrer-Policy' => 'origin',
            'Content-Security-Policy' => "default-src 'none'; form-action https://sep.shaparak.ir; script-src 'nonce-$nonce'; frame-ancestors 'none'",
        ]);
    }

    private function paymentResult(array $result): Response
    {
        $status = $result['status'] === 'PAID' ? 'PREMIUM' : $result['status'];
        $deepLink = config('varagh.payment.app_return_url').'?premium=1&status='.strtolower($result['status']);

        return response(PaymentCallbackController::resultPage($status, $deepLink), 200, [
            'Content-Type' => 'text/html; charset=UTF-8', 'Cache-Control' => 'no-store', 'Referrer-Policy' => 'no-referrer',
        ]);
    }
}
