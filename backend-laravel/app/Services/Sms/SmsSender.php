<?php

namespace App\Services\Sms;

/**
 * Sends the one-time sign-in code by SMS. The implementation is chosen by varagh.auth.sms.provider;
 * adding another gateway means implementing this one method.
 */
interface SmsSender
{
    /**
     * @param  string  $phone  the receiver in E.164 form (+989123456789)
     *
     * @throws SmsException if the gateway did not accept the message
     */
    public function sendCode(string $phone, string $code): void;
}
