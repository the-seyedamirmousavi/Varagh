<?php

namespace App\Services\Sms;

use App\Services\PhoneNumbers;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * sms.ir "verify" (fast send): the code is the CODE parameter of an approved template.
 * POST {base}send/verify with the key in the X-API-KEY header and {mobile, templateId, parameters: [{name, value}]};
 * the answer carries status = 1 on success. The template text uses #CODE# for the code.
 *
 * Written from the provider's public documentation and covered by tests against a mocked gateway, but NOT yet
 * exercised with a live account: send one real code before launch. The key travels in a header, and exception
 * messages are never logged or propagated, so it cannot leak through the log.
 */
class SmsIrSmsSender implements SmsSender
{
    public function sendCode(string $phone, string $code): void
    {
        $config = config('varagh.auth.sms.smsir');
        if ($config['api_key'] === '' || $config['template_id'] === '') {
            throw new SmsException('sms.ir is not configured');
        }
        // sms.ir delivers to Iranian mobiles only.
        if (! str_starts_with($phone, '+98')) {
            throw new SmsException('sms.ir only sends to Iranian numbers');
        }
        try {
            $response = Http::timeout(10)->acceptJson()
                ->withHeaders(['X-API-KEY' => $config['api_key']])
                ->post(rtrim($config['base_url'], '/').'/send/verify', [
                    'mobile' => '0'.substr($phone, 3),
                    'templateId' => (int) $config['template_id'],
                    'parameters' => [['name' => $config['code_parameter'], 'value' => $code]],
                ]);
            $status = (int) ($response->json('status') ?? -1);
        } catch (Throwable $e) {
            Log::warning('sms.ir request failed ('.class_basename($e).') for '.PhoneNumbers::masked($phone));
            throw new SmsException('The SMS gateway is unavailable');
        }
        if ($status !== 1) {
            Log::warning('sms.ir rejected the message for '.PhoneNumbers::masked($phone)." (status {$status})");
            throw new SmsException('The SMS gateway rejected the message');
        }
    }
}
