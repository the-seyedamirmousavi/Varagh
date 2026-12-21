<?php

namespace App\Support;

use Illuminate\Http\Request;
use MaxMind\Db\Reader;
use Throwable;

/**
 * The visitor's country, for choosing what to show them (the banner posters). In order:
 *  1. a country header set by the CDN or host in front of the server (Cloudflare's CF-IPCountry and similar);
 *  2. the free DB-IP "IP to Country Lite" database shipped with the server (resources/geoip, CC BY 4.0;
 *     a newer copy in storage/app/geoip wins), looked up locally, so no request leaves the server.
 * Null when it cannot be told (a private address in development, an unknown range).
 */
final class Geo
{
    private const HEADERS = ['CF-IPCountry', 'X-Country-Code', 'X-Geo-Country', 'CloudFront-Viewer-Country'];

    private static ?Reader $reader = null;

    private static bool $opened = false;

    public static function country(Request $request): ?string
    {
        if ($request->attributes->has('geo.country')) {
            return $request->attributes->get('geo.country');
        }
        $country = self::fromHeaders($request) ?? self::lookup((string) $request->ip());
        $request->attributes->set('geo.country', $country);

        return $country;
    }

    public static function lookup(string $ip): ?string
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return null;
        }
        $reader = self::reader();
        if ($reader === null) {
            return null;
        }
        try {
            $code = $reader->get($ip)['country']['iso_code'] ?? null;
        } catch (Throwable) {
            return null;
        }

        return is_string($code) && preg_match('/^[A-Z]{2}$/', $code) ? $code : null;
    }

    private static function fromHeaders(Request $request): ?string
    {
        foreach (self::HEADERS as $header) {
            $value = strtoupper(trim((string) $request->header($header)));
            // XX: unknown, T1: Tor (Cloudflare)
            if (preg_match('/^[A-Z]{2}$/', $value) && $value !== 'XX' && $value !== 'T1') {
                return $value;
            }
        }
        $server = strtoupper((string) ($request->server('GEOIP_COUNTRY_CODE') ?? ''));

        return preg_match('/^[A-Z]{2}$/', $server) ? $server : null;
    }

    private static function reader(): ?Reader
    {
        if (! self::$opened) {
            self::$opened = true;
            foreach ([storage_path('app/geoip/dbip-country-lite.mmdb'), resource_path('geoip/dbip-country-lite.mmdb')] as $path) {
                if (is_file($path)) {
                    try {
                        self::$reader = new Reader($path);
                        break;
                    } catch (Throwable) {
                        // a broken copy: try the next one
                    }
                }
            }
        }

        return self::$reader;
    }
}
