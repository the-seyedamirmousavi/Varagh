<?php

namespace App\Support;

/** Persian names for the events and screens the app reports, and a one-line description of an event for the admin. */
final class EventLabels
{
    private const EVENTS = [
        'app_open' => 'باز کردن اپ', 'screen_view' => 'رفتن به صفحه', 'tab_select' => 'زدن تب پایین',
        'app_error' => '⚠ خطا در اپ', 'app_crash' => '⛔ بسته شدن ناگهانی اپ (کرش)',
        'feedback_shown' => 'نمایش نظرسنجی', 'feedback_sent' => 'ارسال نظر', 'feedback_dismissed' => 'بستن نظرسنجی',
        'app_background' => 'رفتن اپ به پس‌زمینه', 'app_foreground' => 'برگشت به اپ',
        'book_added' => 'افزودن کتاب به کتابخانه', 'book_opened' => 'باز کردن کتاب', 'reading_session' => 'پایان جلسهٔ مطالعه',
        'store_search' => 'جستجو در فروشگاه', 'store_filter' => 'فیلتر فروشگاه', 'store_book_view' => 'دیدن صفحهٔ کتاب فروشگاه',
        'store_download' => 'دانلود کتاب', 'store_purchase_started' => 'شروع خرید (نسخه‌های قدیمی)', 'store_get_gold' => 'طلایی شو از صفحهٔ کتاب', 'store_filters_toggle' => 'باز/بستن جستجو و فیلتر',
        'annotation_saved' => 'ذخیرهٔ یادداشت/هایلایت', 'book_copy_exported' => 'ذخیرهٔ نسخه‌ای از کتاب',
        'login_started' => 'شروع ورود', 'login_succeeded' => 'ورود موفق', 'login_failed' => 'ورود ناموفق', 'logout' => 'خروج از حساب',
        'setting_changed' => 'تغییر تنظیمات', 'store_banner_opened' => 'زدن بنر فروشگاه', 'premium_sheet_opened' => 'باز کردن خرید اشتراک طلایی',
        'premium_activated' => 'فعال شدن اشتراک طلایی', 'premium_purchase_started' => 'شروع پرداخت اشتراک طلایی', 'audio_opened' => 'باز کردن کتاب صوتی',
    ];

    private const SCREENS = [
        'library' => 'کتابخانه', 'store' => 'فروشگاه', 'history' => 'تاریخچه', 'social' => 'خوانندگان', 'profile' => 'نمایه',
        'settings' => 'تنظیمات', 'reader' => 'خواندن کتاب', 'book_detail' => 'جزئیات کتاب', 'login' => 'ورود', 'store_book' => 'کتاب فروشگاه',
        'profile_edit' => 'ویرایش نمایه', 'audio_player' => 'پخش‌کننده صوتی',
        'voices' => 'صداها', 'studio' => 'استودیو', 'studio_editor' => 'ساخت صدا', 'recorder' => 'ضبط صدا', 'voice_detail' => 'صفحهٔ صدا',
        'voice_category' => 'دستهٔ صداها', 'creator' => 'صفحهٔ سازنده', 'business' => 'حالت کسب‌وکار', 'referral' => 'دعوت دوستان',
        'discover' => 'پیدا کردن خواننده‌ها', 'public_profile' => 'نمایهٔ دیگران', 'profile_setup' => 'تکمیل نمایه', 'year_review' => 'کارنامهٔ سال',
        'year_archive' => 'کارنامه‌های قبلی', 'bottom_bar' => 'نوار پایین', 'unknown' => 'نامشخص',
    ];

    public static function event(string $name): string
    {
        return self::EVENTS[$name] ?? $name;
    }

    public static function screen(?string $name): string
    {
        return $name === null || $name === '' ? '—' : (self::SCREENS[$name] ?? $name);
    }

    /** 75 becomes "1 دقیقه و 15 ثانیه"; null becomes a dash. */
    public static function duration(null|int|float $seconds): string
    {
        if ($seconds === null) {
            return '—';
        }
        $s = (int) round($seconds);
        if ($s < 60) {
            return $s.' ثانیه';
        }
        if ($s < 3600) {
            return intdiv($s, 60).' دقیقه'.($s % 60 ? ' و '.($s % 60).' ثانیه' : '');
        }

        return intdiv($s, 3600).' ساعت'.(intdiv($s % 3600, 60) ? ' و '.intdiv($s % 3600, 60).' دقیقه' : '');
    }

    public static function when(?int $ms, string $format = 'Y-m-d H:i'): string
    {
        return $ms === null ? '—' : \Carbon\Carbon::createFromTimestampMs($ms, config('app.timezone'))->format($format);
    }

    /** "از فروشگاه ← نمایه (بار سوم، ۱۲ ثانیه در صفحهٔ قبل)" and the like. */
    public static function describe(array $e): string
    {
        $p = $e['props'] ?? [];
        $s = fn (string $k) => isset($p[$k]) ? (string) $p[$k] : null;
        $parts = match ($e['name']) {
            'app_crash' => array_filter([
                $s('exception') !== null ? 'نوع کرش '.$s('exception') : null,
                $s('at') !== null ? 'محل '.$s('at') : null,
                $s('app_version') !== null ? 'نسخه '.$s('app_version') : null,
                $s('crashed_at') !== null ? self::when((int) $s('crashed_at'), 'Y-m-d H:i:s') : null,
                $s('frames') ?: null,
            ]),
            'screen_view' => array_filter([
                self::screen($e['screen'] ?? null),
                $s('from') !== null ? 'از '.self::screen($s('from')) : null,
                $s('visit') !== null ? 'بار '.$s('visit') : null,
                $s('prev_seconds') !== null ? $s('prev_seconds').' ثانیه در صفحهٔ قبل' : null,
            ]),
            'tab_select' => array_filter([$s('from') !== null ? 'از '.self::screen($s('from')) : null, 'به تب '.self::screen($s('tab')), ! empty($p['reselect']) ? 'دوباره زدن همان تب' : null]),
            'app_background' => array_filter([$s('foreground_seconds') !== null ? $s('foreground_seconds').' ثانیه در جلو بود' : null]),
            'app_foreground' => array_filter([$s('background_seconds') !== null ? $s('background_seconds').' ثانیه در پس‌زمینه بود' : null]),
            'store_search' => array_filter([$s('query') !== null ? '«'.$s('query').'»' : null]),
            'store_filters_toggle' => [! empty($p['open']) ? 'باز شد' : 'بسته شد'],
            'reading_session' => array_filter([$s('title'), $s('pages_read') !== null ? $s('pages_read').' صفحه' : null, $s('seconds') !== null ? $s('seconds').' ثانیه' : null]),
            default => array_values(array_map(fn ($k, $v) => $k.'='.(is_bool($v) ? ($v ? 'true' : 'false') : (string) $v), array_keys($p), $p)),
        };

        return implode(' · ', $parts);
    }
}
