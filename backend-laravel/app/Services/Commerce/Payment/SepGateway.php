<?php

namespace App\Services\Commerce\Payment;

use App\Models\PremiumOrder;
use App\Support\PublicUrls;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

final class SepGateway
{
    public const ID = 'SEP';
    public const CHECKOUT = 'https://sep.shaparak.ir/OnlinePG/OnlinePG';
    private const VERIFY = 'https://sep.shaparak.ir/verifyTxnRandomSessionkey/ipg/VerifyTransaction';

    public function enabled(): bool
    {
        return config('varagh.sep.enabled') === true && (int) config('varagh.sep.terminal') > 0;
    }

    public function initiate(PremiumOrder $order): array
    {
        return $this->initiateAmount($order->currency, (int) $order->amount);
    }

    public function initiateAmount(string $currency, int $amount): array
    {
        if ($currency !== 'IRR' || $amount <= 0) {
            throw new ProviderException('SEP requires a positive amount in IRR');
        }
        $terminal = (int) config('varagh.sep.terminal');
        $reservation = bin2hex(random_bytes(16));
        try {
            $response = Http::acceptJson()->connectTimeout(4)->timeout(12)->withoutRedirecting()->post(self::CHECKOUT, [
                'action' => 'token',
                'TerminalId' => (string) $terminal,
                'Amount' => $amount,
                'ResNum' => $reservation,
                'RedirectUrl' => PublicUrls::api('/premium/sep/return'),
                'TokenExpiryInMin' => (int) config('varagh.sep.expiry', 20),
            ]);
        } catch (ConnectionException) {
            throw new ProviderException('SEP_CONNECTION_ERROR');
        }
        $token = $response->json('token');
        if (! $response->successful()) {
            throw new ProviderException('SEP_HTTP_'.$response->status());
        }
        if ((int) $response->json('status') !== 1) {
            $code = filter_var($response->json('errorCode'), FILTER_VALIDATE_INT);
            throw new ProviderException($code === false ? 'SEP_INVALID_RESPONSE' : 'SEP_TOKEN_ERROR_'.$code);
        }
        if (! is_string($token) || ! preg_match('/\A[A-Za-z0-9_-]{16,128}\z/D', $token)) {
            throw new ProviderException('SEP_TOKEN_FORMAT');
        }

        return [
            'reference' => $terminal.':'.hash('sha256', $reservation),
            'paymentUrl' => PublicUrls::api('/premium/sep/start').'#'.$token,
        ];
    }

    public function verify(string $reference, int $terminal, int $amount): bool
    {
        try {
            $response = Http::acceptJson()->connectTimeout(3)->timeout(8)->withoutRedirecting()->post(self::VERIFY, [
                'RefNum' => $reference,
                'TerminalNumber' => $terminal,
            ]);
        } catch (ConnectionException) {
            return false;
        }
        $detail = $response->json('TransactionDetail');
        return $response->successful() && $response->json('Success') === true
            && in_array($response->json('ResultCode'), [0, '0'], true)
            && is_array($detail) && ($detail['RefNum'] ?? null) === $reference
            && filter_var($detail['TerminalNumber'] ?? null, FILTER_VALIDATE_INT) === $terminal
            && filter_var($detail['OrginalAmount'] ?? null, FILTER_VALIDATE_INT) === $amount
            && filter_var($detail['AffectiveAmount'] ?? null, FILTER_VALIDATE_INT) === $amount;
    }
}
