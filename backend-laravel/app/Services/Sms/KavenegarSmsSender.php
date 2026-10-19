<?php

namespace App\Services\Sms;

use App\Services\PhoneNumbers;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Kavenegar (kavenegar.com) "verify lookup": the code is the token of an approved template.
 * GET {base}{apiKey}/verify/lookup.json?receptor=...&token=...&template=...; the answer carries
 * return.status = 200 on success.
 *
 * Written from the provider's public documentation and covered by tests against a mocked gateway, but
 * NOT yet exercised with a live account: check the template name and the response handling with a real
 * key before launch. The API key is part of the URL, so exception messages (which contain the URL) are
 * never logged or propagated.
 */
class KavenegarSmsSender implements SmsSender
{
    public function sendCode(string $phone, string $code): void
    {
        $config = config('varagh.auth.sms.kavenegar');
        if ($config['api_key'] === '' || $config['template'] === '') {
            throw new SmsException('Kavenegar is not configured');
        }
        $base = rtrim($config['base_url'], '/').'/';
        try {
            $response = Http::timeout(10)->acceptJson()->get($base.rawurlencode($config['api_key']).'/verify/lookup.json', [
                'receptor' => self::receptor($phone),
                'token' => $code,
                'template' => $config['template'],
            ]);
            $status = (int) ($response->json('return.status') ?? -1);
        } catch (Throwable $e) {
            Log::warning('Kavenegar request failed ('.class_basename($e).') for '.PhoneNumbers::masked($phone));
            throw new SmsException('The SMS gateway is unavailable');
        }
        if ($status !== 200) {
            Log::warning('Kavenegar rejected the message for '.PhoneNumbers::masked($phone)." (status {$status})");
            throw new SmsException('The SMS gateway rejected the message');
        }
    }

    /** Kavenegar takes Iranian numbers in local form (0912...); other countries as digits with the country code. */
    private static function receptor(string $e164): string
    {
        return str_starts_with($e164, '+98') ? '0'.substr($e164, 3) : substr($e164, 1);
    }
}
