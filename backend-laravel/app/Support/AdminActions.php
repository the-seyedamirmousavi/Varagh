<?php

namespace App\Support;

/** The audit log in words for the panel: «کتاب منتشر شد: رباعیات خیام» instead of BookBOOK_PUBLISHED id=…. */
final class AdminActions
{
    private const LABELS = [
        'BOOK_CREATED' => 'کتاب ساخته شد', 'BOOK_UPDATED' => 'کتاب ویرایش شد', 'BOOK_PUBLISHED' => 'کتاب منتشر شد', 'BOOK_DELETED' => 'کتاب حذف شد',
        'BOOK_PDF_UPLOADED' => 'فایل PDF کتاب بارگذاری شد', 'BOOK_PDF_REMOVED' => 'فایل PDF کتاب حذف شد', 'BOOK_COVER_UPLOADED' => 'جلد کتاب بارگذاری شد',
        'BOOK_EDITION_UPLOADED' => 'زبان تازه‌ای به کتاب اضافه شد', 'BOOK_EDITION_REMOVED' => 'یک زبان کتاب حذف شد',
        'BOOK_POSTER_UPLOADED' => 'پوستر بنر بارگذاری شد', 'BOOK_POSTER_REMOVED' => 'پوستر بنر حذف شد', 'BOOKS_ACCESS_SET' => 'دسترسی کتاب‌ها عوض شد',
        'AUDIOBOOK_TOGGLED' => 'نسخهٔ صوتی روشن یا خاموش شد', 'AUDIO_TRACK_ADDED' => 'بخش صوتی اضافه شد', 'AUDIO_TRACK_UPDATED' => 'بخش صوتی ویرایش شد',
        'AUDIO_TRACK_DELETED' => 'بخش صوتی حذف شد', 'AUDIO_TRACKS_REORDERED' => 'ترتیب بخش‌های صوتی عوض شد',
        'CATEGORY_CREATED' => 'دسته ساخته شد', 'CATEGORY_UPDATED' => 'دسته ویرایش شد', 'CATEGORY_DELETED' => 'دسته حذف شد',
        'ENTITLEMENT_GRANTED' => 'کتابی به کاربر داده شد', 'ENTITLEMENT_REVOKED' => 'کتابی از کاربر پس گرفته شد', 'ENTITLEMENT_BLOCKED' => 'دسترسی کاربر به کتابی بسته شد',
        'ENTITLEMENT_UNBLOCKED' => 'دسترسی کاربر به کتابی باز شد', 'ENTITLEMENT_REACTIVATED' => 'دسترسی کاربر دوباره باز شد',
        'PREMIUM_GRANTED' => 'کسی طلایی شد (از پنل)', 'PREMIUM_REVOKED' => 'اشتراک طلایی لغو شد', 'PREMIUM_PURCHASED' => 'اشتراک طلایی خریده شد',
        'PREMIUM_GIFT_CREATED' => 'هدیهٔ نصب شروع شد', 'PREMIUM_GIFT_GIVEN' => 'هدیهٔ نصب داده شد', 'PREMIUM_PLAN_CREATED' => 'پلن طلایی ساخته شد',
        'PREMIUM_CLAIMED' => 'طلایی گوشی به حساب منتقل شد', 'REFERRAL_REDEEMED' => 'کد دعوت استفاده شد', 'REFERRAL_REWARD' => 'جایزهٔ دعوت داده شد',
        'USER_REGISTERED' => 'ثبت‌نام با ایمیل', 'USER_REGISTERED_PHONE' => 'ثبت‌نام با شماره', 'USER_REGISTERED_OIDC' => 'ثبت‌نام با گوگل',
        'USER_LOGIN' => 'ورود با ایمیل', 'USER_LOGIN_PHONE' => 'ورود با شماره', 'USER_LOGIN_OIDC' => 'ورود با گوگل',
        'USER_LOGOUT' => 'خروج از حساب', 'USER_LOGOUT_ALL' => 'خروج از همهٔ گوشی‌ها', 'REFRESH_TOKEN_REUSE' => '⚠ استفادهٔ دوباره از نشست قدیمی (نشست بسته شد)',
        'VOICE_CREATED' => 'صدای تازه ساخته شد', 'VOICE_PUBLISHED' => 'صدا منتشر شد', 'BUSINESS_ENABLED' => 'حالت کسب‌وکار روشن شد', 'BUSINESS_DISABLED' => 'حالت کسب‌وکار خاموش شد',
        'MONTH_CLOSED' => 'حساب ماه بسته شد', 'CREATOR_PAID' => 'به سازنده پرداخت شد', 'PAYOUT_REQUESTED' => 'سازنده درخواست برداشت داد',
        'PAYOUT_REJECTED' => 'درخواست برداشت رد شد', 'PAYOUT_ACCOUNT_SET' => 'شبای سازنده ثبت شد',
        'DEVELOPER_TOKEN_CREATED' => 'توکن توسعه‌دهنده ساخته شد', 'DEVELOPER_TOKEN_REVOKED' => 'توکن توسعه‌دهنده باطل شد',
        'REVENUE_SETTINGS_SAVED' => 'مدل درآمد تنظیم شد', 'PREMIUM_PRICES_SET' => 'قیمت پلن‌ها عوض شد', 'VOICE_GOLD_APPROVED' => 'صدای طلایی تأیید شد',
        'VOICE_GOLD_REJECTED' => 'صدای طلایی رایگان ماند',         'ROADMAP_UPDATED' => 'نقشهٔ اهداف تنظیم شد', 'ORDER_CREATED' => 'سفارش ساخته شد', 'ORDER_PAID' => 'سفارش پرداخت شد', 'ORDER_PAID_FREE' => 'کتاب رایگان گرفته شد', 'ORDER_CANCELLED' => 'سفارش لغو شد',
        'ORDER_REFUNDED' => 'سفارش بازپرداخت شد', 'PAYMENT_INITIATED' => 'پرداخت شروع شد', 'PAYMENT_FAILED' => 'پرداخت ناموفق', 'PAYMENT_CANCELLED' => 'پرداخت لغو شد',
        'PAYMENT_REPLAY_REJECTED' => '⚠ تأیید تکراری پرداخت رد شد', 'DUPLICATE_PAYMENT_NEEDS_REFUND' => '⚠ پرداخت تکراری؛ باید برگردانده شود',
        'PAYMENT_AFTER_REFUND_NEEDS_REVIEW' => '⚠ پرداخت بعد از بازپرداخت؛ بررسی کنید',
        'PUSH_SENT' => 'اعلان فرستاده شد', 'SURVEY_SETTINGS_SAVED' => 'تنظیمات نظرسنجی عوض شد',
    ];

    /** «صدا منتشر شد · Local test voice»: the action in words, plus the details when they are words too (a title), not ids. */
    public static function describe(string $action, ?string $details): string
    {
        $label = self::LABELS[$action] ?? str_replace('_', ' ', strtolower($action));
        $details = trim((string) $details);
        $human = $details !== '' && ! str_contains($details, '=') && ! preg_match('/[0-9a-f]{8}-[0-9a-f]{4}/i', $details);

        return $human ? $label.' · '.mb_substr($details, 0, 80) : $label;
    }

    /** Order and payment states in Persian. */
    public static function status(string $status): string
    {
        return [
            'PENDING' => 'در انتظار پرداخت', 'PAID' => 'پرداخت‌شده', 'FAILED' => 'ناموفق', 'CANCELLED' => 'لغو شده', 'EXPIRED' => 'منقضی',
            'REFUNDED' => 'بازپرداخت‌شده', 'DISPUTED' => 'اعتراض‌شده',
        ][$status] ?? $status;
    }
}
