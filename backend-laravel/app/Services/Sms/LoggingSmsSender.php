<?php

namespace App\Services\Sms;

use App\Services\PhoneNumbers;
use Illuminate\Support\Facades\Log;

/** Development gateway: the code is written to the server log instead of being sent. */
class LoggingSmsSender implements SmsSender
{
    public function sendCode(string $phone, string $code): void
    {
        Log::warning('SMS (development gateway, nothing was sent) to '.PhoneNumbers::masked($phone).': sign-in code '.$code);
    }
}
