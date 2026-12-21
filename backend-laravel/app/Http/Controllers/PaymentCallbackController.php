<?php

namespace App\Http\Controllers;

use App\Services\Commerce\Payment\PaymentService;
use App\Services\Commerce\Payment\SandboxPaymentProvider;
use App\Support\ApiException;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Public endpoints the gateway talks to. They need no bearer token because they authenticate by
 * verification: the callback only names an attempt, and the server asks the gateway whether it was paid;
 * webhooks must carry a valid signature.
 */
class PaymentCallbackController extends Controller
{
    public function __construct(private readonly PaymentService $payments)
    {
    }

    /** Gateway return URL. Verifies the payment server-side, then shows a result page that opens the app. */
    public function callback(Request $request, string $provider): Response
    {
        $result = $this->payments->handleCallback($provider, $request->query());
        $status = strtolower($result['status']);
        $deepLink = config('varagh.payment.app_return_url').'?status='.$status
            .($result['orderId'] === null ? '' : '&order='.$result['orderId']);

        return response(self::resultPage($result['status'], $deepLink), 200, [
            'Content-Type' => 'text/html; charset=UTF-8',
            'Cache-Control' => 'no-store',
            'Referrer-Policy' => 'no-referrer',
        ]);
    }

    /** Signed gateway notification (refund / dispute). */
    public function webhook(Request $request, string $provider): Response
    {
        $this->payments->handleWebhook($provider, array_map(fn ($v) => $v[0] ?? null, $request->headers->all()), $request->getContent());

        return response()->noContent();
    }

    /** The page the gateway returns the browser to: the outcome in Persian and English, then back to the app. */
    public static function resultPage(string $status, string $deepLink): string
    {
        [$fa, $en] = match ($status) {
            'PAID' => ['پرداخت با موفقیت انجام شد', 'Payment successful'],
            'PREMIUM' => ['اشتراک طلایی شما فعال شد ✨', 'Your premium membership is active'],
            'CANCELLED' => ['پرداخت لغو شد', 'Payment cancelled'],
            'PENDING' => ['پرداخت در حال بررسی است', 'Payment is being confirmed'],
            default => ['پرداخت ناموفق بود', 'Payment failed'],
        };
        $link = e($deepLink);

        return '<!doctype html><html lang="fa" dir="rtl"><head><meta charset="utf-8">'
            .'<meta name="viewport" content="width=device-width,initial-scale=1">'
            .'<meta http-equiv="refresh" content="1;url='.$link.'"><title>ورق</title>'
            .'<style>body{font-family:system-ui,sans-serif;background:#f7f7f7;color:#111;display:flex;'
            .'min-height:100vh;align-items:center;justify-content:center;margin:0}'
            .'.c{background:#fff;border-radius:16px;padding:32px;max-width:340px;text-align:center}'
            .'a{display:inline-block;margin-top:16px;background:#2b2b2b;color:#fff;border-radius:12px;'
            .'padding:12px 24px;text-decoration:none}</style></head><body><div class="c"><h2>'.$fa.'</h2>'
            .'<p dir="ltr">'.$en.'</p><a href="'.$link.'">بازگشت به ورق · Back to Varagh</a></div></body></html>';
    }
}
