<?php

namespace App\Support;

use RuntimeException;
use Throwable;

/**
 * "The server is not set up yet": a problem the owner of the hosting account can fix (database login, a missing
 * extension, a read-only folder). Shown as a plain sentence instead of an anonymous 500. The sentences never
 * contain the login, the password or the host, only what to fix.
 */
final class SetupException extends RuntimeException
{
    public static function storageNotWritable(string $path): self
    {
        return new self("پوشهٔ {$path} برای وب‌سرور قابل نوشتن نیست؛ در مدیر فایل هاست مجوز آن را روی 775 (یا 755 با مالک درست) بگذارید.");
    }

    public static function noDatabaseConfigured(): self
    {
        return new self('اطلاعات دیتابیس پیدا نشد: فایل .env را کنار پوشهٔ app بسازید و DB_USERNAME و DB_PASSWORD (و در صورت لزوم DB_DATABASE) را در آن بنویسید.');
    }

    /** What went wrong when the database could not be reached or filled, in words the owner can act on. */
    public static function fromDatabase(Throwable $e, bool $whileMigrating = false): self
    {
        $text = $e->getMessage();
        $previous = $e->getPrevious();
        while ($previous !== null) {
            $text .= ' '.$previous->getMessage();
            $previous = $previous->getPrevious();
        }
        $reason = match (true) {
            str_contains($text, 'could not find driver') => 'افزونهٔ PHP برای MySQL (pdo_mysql) روی این هاست فعال نیست؛ از پنل هاست در بخش انتخاب نسخهٔ PHP / Extensions روشنش کنید.',
            (bool) preg_match('/\[1045\]|Access denied for user .* \(using password/i', $text) => 'نام کاربری یا رمز دیتابیس درست نیست؛ DB_USERNAME و DB_PASSWORD را در .env بررسی کنید.',
            (bool) preg_match('/\[1049\]|Unknown database/i', $text) => 'دیتابیسی با این نام وجود ندارد؛ DB_DATABASE را بررسی کنید (در بیشتر هاست‌ها نام دیتابیس با پیشوندِ نام کاربری هاست شروع می‌شود).',
            (bool) preg_match('/\[1044\]|Access denied for user .* to database/i', $text) => 'این کاربر دسترسی به این دیتابیس ندارد؛ در پنل هاست کاربر را به دیتابیس اضافه کنید و همهٔ مجوزها را بدهید.',
            (bool) preg_match('/\[(2002|2003|2006|2013)\]|Connection refused|No such file or directory|getaddrinfo/i', $text) => 'به سرور دیتابیس وصل نشد؛ در .env خط DB_HOST=localhost را امتحان کنید (و اگر نشد، آدرسی که هاست داده).',
            (bool) preg_match('/\[1142\]|\[1044\]|CREATE command denied/i', $text) => 'کاربر دیتابیس اجازهٔ ساخت جدول (CREATE) ندارد؛ در پنل هاست همهٔ مجوزهای کاربر روی دیتابیس را فعال کنید.',
            (bool) preg_match('/\[(1071|1709)\]|Specified key was too long/i', $text) => 'نسخهٔ MySQL/MariaDB هاست قدیمی است و ایندکس‌ها را نمی‌پذیرد؛ نسخهٔ جدیدتر (MySQL 5.7+ یا MariaDB 10.3+) را از پنل هاست انتخاب کنید.',
            default => $whileMigrating
                ? 'ساخت جدول‌ها ناموفق بود: '.mb_substr(preg_replace('/\s+/', ' ', strtok($e->getMessage(), "\n") ?: ''), 0, 220)
                : 'اتصال به دیتابیس ناموفق بود؛ جزئیات دقیق در فایل storage/logs/laravel.log هست.',
        };

        return new self($reason, 0, $e);
    }
}
