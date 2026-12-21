<?php

namespace App\Services\Sms;

/** Which SMS gateways are real (LOG only prints to the log) and what each one needs in the configuration. */
final class SmsGateway
{
    /** provider => [config key, the .env names whose values must be filled in] */
    private const REQUIRED = [
        'KAVENEGAR' => ['kavenegar', ['api_key' => 'VARAGH_KAVENEGAR_API_KEY', 'template' => 'VARAGH_KAVENEGAR_TEMPLATE']],
        'SMSIR' => ['smsir', ['api_key' => 'VARAGH_SMSIR_API_KEY', 'template_id' => 'VARAGH_SMSIR_TEMPLATE_ID']],
    ];

    /** @param  array<string, mixed>  $sms  the "varagh.auth.sms" configuration */
    public static function isReal(array $sms): bool
    {
        return isset(self::REQUIRED[strtoupper((string) ($sms['provider'] ?? ''))]);
    }

    /**
     * The .env names still empty for the chosen gateway ("A and B"), or null when it is fully configured.
     *
     * @param  array<string, mixed>  $sms
     */
    public static function missing(array $sms): ?string
    {
        [$key, $fields] = self::REQUIRED[strtoupper((string) ($sms['provider'] ?? ''))] ?? [null, []];
        $empty = [];
        foreach ($fields as $field => $env) {
            if ((string) ($sms[$key][$field] ?? '') === '') {
                $empty[] = $env;
            }
        }

        return $empty === [] ? null : implode(' and ', $empty);
    }

    /** @param  array<string, mixed>  $sms */
    public static function ready(array $sms): bool
    {
        return self::isReal($sms) && self::missing($sms) === null;
    }
}
