<?php

namespace App\Support;

use Illuminate\Http\Request;

/**
 * Which banner poster a visitor sees. The country (from the IP, see [Geo]) gives a language: Iran, Afghanistan and
 * Tajikistan Persian; Russia, Belarus, Kazakhstan and Kyrgyzstan Russian; everyone else English (all configurable in
 * config/varagh.php "posters"). A book without a poster in that language shows English, then Persian, then any it has.
 */
final class Posters
{
    /** The poster language for the visitor of [$request]. */
    public static function languageFor(Request $request): string
    {
        $country = Geo::country($request);
        $map = (array) config('varagh.posters.countries', []);
        if ($country !== null && isset($map[$country])) {
            return (string) $map[$country];
        }

        return (string) config('varagh.posters.default', 'en');
    }

    /**
     * The language to show among the posters a book has ([$available] language => version), or null if it has none.
     *
     * @param  array<string, int>  $available
     */
    public static function pick(array $available, string $wanted): ?string
    {
        if ($available === []) {
            return null;
        }
        foreach ([$wanted, ...(array) config('varagh.posters.fallback', ['en', 'fa'])] as $language) {
            if (isset($available[$language])) {
                return $language;
            }
        }

        return array_key_first($available);
    }
}
