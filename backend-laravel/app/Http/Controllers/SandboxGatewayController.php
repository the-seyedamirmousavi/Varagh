<?php

namespace App\Http\Controllers;

use App\Services\Commerce\Payment\CryptoSandboxPaymentProvider;
use App\Services\Commerce\Payment\SandboxPaymentProvider;
use App\Support\ApiException;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** The simulated payment page (development and tests only; the routes answer 404 unless the sandbox is enabled). */
class SandboxGatewayController extends Controller
{
    public function __construct(private readonly SandboxPaymentProvider $sandbox, private readonly CryptoSandboxPaymentProvider $cryptoSandbox)
    {
    }

    public function page(string $reference): Response
    {
        $this->requireEnabled();
        $s = $this->sandbox->session($reference) ?? throw ApiException::notFound('NOT_FOUND', 'Not found');
        $ref = e($s['reference']);
        $html = '<!doctype html><html><head><meta charset="utf-8"><title>Sandbox gateway</title></head><body>'
            .'<h2>Sandbox payment (not real money)</h2><p>Amount: '.(int) $s['amount'].' '.e($s['currency'])
            .'</p><form method="post" action="/v1/payments/sandbox/pay/'.$ref.'/complete">'
            .'<button name="result" value="pay">Pay</button> '
            .'<button name="result" value="cancel">Cancel</button></form></body></html>';

        return response($html, 200, ['Content-Type' => 'text/html; charset=UTF-8', 'Cache-Control' => 'no-store']);
    }

    public function complete(Request $request, string $reference): Response
    {
        $this->requireEnabled();
        $redirect = $this->sandbox->complete($reference, $request->input('result') === 'pay')
            ?? throw ApiException::notFound('NOT_FOUND', 'Not found');

        return response('', 303, ['Location' => $redirect]);
    }

    private function requireEnabled(): void
    {
        if (! $this->sandbox->isEnabled() && ! $this->cryptoSandbox->isEnabled()) {
            throw ApiException::notFound('NOT_FOUND', 'Not found');
        }
    }
}
