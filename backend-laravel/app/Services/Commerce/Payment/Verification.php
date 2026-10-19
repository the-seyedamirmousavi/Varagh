<?php

namespace App\Services\Commerce\Payment;

/** Result shapes of PaymentProvider::verify(). */
final class Verification
{
    public static function succeeded(string $paymentId): array
    {
        return ['outcome' => 'SUCCEEDED', 'paymentId' => $paymentId, 'reason' => null];
    }

    public static function failed(string $reason): array
    {
        return ['outcome' => 'FAILED', 'paymentId' => null, 'reason' => $reason];
    }

    public static function pending(string $reason): array
    {
        return ['outcome' => 'PENDING', 'paymentId' => null, 'reason' => $reason];
    }
}
