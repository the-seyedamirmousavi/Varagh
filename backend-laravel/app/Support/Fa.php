<?php

namespace App\Support;

/** Small helpers for Persian pages of the website. */
final class Fa
{
    /** "1,234" -> "۱٬۲۳۴". */
    public static function num(int|float|string $value, bool $group = true): string
    {
        $text = is_numeric($value) && $group ? number_format((float) $value) : (string) $value;

        return strtr($text, ['0' => '۰', '1' => '۱', '2' => '۲', '3' => '۳', '4' => '۴', '5' => '۵', '6' => '۶', '7' => '۷', '8' => '۸', '9' => '۹', ',' => '٬']);
    }

    /** "رایگان", or the price in toman (the store keeps rials). */
    public static function price(array $price): string
    {
        $amount = (int) ($price['amount'] ?? 0);
        if ($amount <= 0) {
            return 'رایگان';
        }
        if (($price['currency'] ?? 'IRR') === 'IRR') {
            return self::num(intdiv($amount, 10)).' تومان';
        }

        return self::num($amount).' '.($price['currency'] ?? '');
    }
}
