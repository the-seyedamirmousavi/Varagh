<?php

namespace App\Support;

use App\Models\Book;
use App\Models\User;
use Illuminate\Http\Request;

/**
 * Where the reader is, and so what they see: readers in Iran get Persian and prices in toman (rials on the wire),
 * everyone else English and US dollars. In order:
 *  1. the account's country (from the identity provider at sign-in: Google's locale, when it gives one);
 *  2. the phone's own country (SIM / mobile network, sent by the app as X-Device-Country);
 *  3. the IP address (see Geo).
 * Without any of them (a local address in development) the reader is taken to be in Iran, the app's home.
 */
final class Region
{
    /** @return array{country: ?string, region: string, currency: string, language: string, source: string} */
    public static function of(Request $request): array
    {
        if ($request->attributes->has('region')) {
            return $request->attributes->get('region');
        }
        [$country, $source] = self::country($request);
        $region = self::describe($country, $source);
        $request->attributes->set('region', $region);

        return $region;
    }

    /** For code without a request at hand (the current one, or Iran). */
    public static function current(): array
    {
        return app()->bound('request') ? self::of(request()) : self::describe(null, 'DEFAULT');
    }

    public static function isInternational(?Request $request = null): bool
    {
        return ($request ? self::of($request) : self::current())['region'] === 'INTL';
    }

    /** @return array{country: ?string, region: string, currency: string, language: string, source: string} */
    public static function describe(?string $country, string $source): array
    {
        $toman = in_array($country ?? 'IR', (array) config('varagh.region.toman_countries', ['IR']), true);
        $persian = in_array($country ?? 'IR', (array) config('varagh.region.persian_countries', ['IR', 'AF', 'TJ']), true);

        return [
            'country' => $country, 'region' => $toman ? 'IR' : 'INTL', 'currency' => $toman ? 'IRR' : 'USD',
            'language' => $persian ? 'fa' : 'en', 'source' => $source,
        ];
    }

    /** @return array{0: ?string, 1: string} the country and where it came from */
    private static function country(Request $request): array
    {
        $userId = CurrentUser::id();
        if ($userId !== null && ($c = User::whereKey($userId)->value('country')) !== null) {
            return [$c, 'ACCOUNT'];
        }
        if (($c = self::deviceCountry($request)) !== null) {
            return [$c, 'DEVICE'];
        }
        if (($c = Geo::country($request)) !== null) {
            return [$c, 'IP'];
        }

        return [null, 'DEFAULT'];
    }

    public static function deviceCountry(Request $request): ?string
    {
        $value = strtoupper(trim((string) $request->header('X-Device-Country')));

        return preg_match('/^[A-Z]{2}$/', $value) ? $value : null;
    }

    /**
     * The country an identity provider's ID token gives, if any: Google sends a "locale" such as "en-GB" or
     * "fa" (Persian alone is taken as Iran); others may send a "country" or an address.
     */
    public static function fromClaims(array $claims): ?string
    {
        foreach (['country', 'address.country'] as $key) {
            $v = data_get($claims, $key);
            if (is_string($v) && preg_match('/^[A-Za-z]{2}$/', trim($v))) {
                return strtoupper(trim($v));
            }
        }
        $locale = str_replace('_', '-', trim((string) ($claims['locale'] ?? '')));
        if (preg_match('/^[a-z]{2,3}-([A-Za-z]{2})\b/', $locale, $m)) {
            return strtoupper($m[1]);
        }

        return strtolower($locale) === 'fa' ? 'IR' : null;
    }

}
