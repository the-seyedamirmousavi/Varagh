<?php

namespace App\Support;

/** Language codes of book editions ("fa", "en", "pt-BR"...) and their names for the admin panel. */
final class Languages
{
    /** The languages the panel offers in its list; any other valid code can still be typed. */
    public const NAMES = [
        'fa' => 'فارسی', 'en' => 'انگلیسی (English)', 'ar' => 'عربی (العربية)', 'tr' => 'ترکی (Türkçe)',
        'ku' => 'کردی (Kurdî)', 'ckb' => 'کردی سورانی (کوردی)', 'az' => 'آذری (Azərbaycan)', 'ps' => 'پشتو (پښتو)',
        'ur' => 'اردو (اردو)', 'de' => 'آلمانی (Deutsch)', 'fr' => 'فرانسوی (Français)', 'es' => 'اسپانیایی (Español)',
        'it' => 'ایتالیایی (Italiano)', 'ru' => 'روسی (Русский)', 'zh' => 'چینی (中文)', 'ja' => 'ژاپنی (日本語)',
    ];

    /** Lower-cased language, upper-cased region ("PT-br" -> "pt-BR"), or null when it is not a language code. */
    public static function normalize(?string $code): ?string
    {
        $code = trim((string) $code);
        if (! preg_match('/^([A-Za-z]{2,3})(?:[-_]([A-Za-z]{2}|\d{3}))?$/', $code, $m)) {
            return null;
        }

        return strtolower($m[1]).(isset($m[2]) && $m[2] !== '' ? '-'.strtoupper($m[2]) : '');
    }

    public static function name(string $code): string
    {
        return self::NAMES[$code] ?? self::NAMES[explode('-', $code)[0]] ?? $code;
    }
}
