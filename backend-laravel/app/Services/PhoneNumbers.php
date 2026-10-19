<?php

namespace App\Services;

/**
 * Turns whatever a reader typed into one canonical form, E.164 ("+989123456789"), so the same person
 * cannot own two accounts by writing their number differently. Persian and Arabic digits are accepted.
 * Iranian numbers are recognised in the forms people really write (0912..., 912..., 98912..., +98912...,
 * 0098912...).
 */
final class PhoneNumbers
{
    /** @return string|null the E.164 number, or null if the input is not a plausible mobile number */
    public static function normalize(?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }
        $digits = '';
        $plus = false;
        foreach (preg_split('//u', trim($raw), -1, PREG_SPLIT_NO_EMPTY) as $c) {
            $cp = mb_ord($c, 'UTF-8');
            if ($c >= '0' && $c <= '9') {
                $digits .= $c;
            } elseif ($cp >= 0x06F0 && $cp <= 0x06F9) { // Persian digits
                $digits .= chr(ord('0') + $cp - 0x06F0);
            } elseif ($cp >= 0x0660 && $cp <= 0x0669) { // Arabic-Indic digits
                $digits .= chr(ord('0') + $cp - 0x0660);
            } elseif ($c === '+' && $digits === '' && ! $plus) {
                $plus = true;
            } elseif (in_array($c, [' ', '-', '(', ')', "\u{200C}", "\u{200F}", "\u{200E}"], true)) {
                // formatting characters are ignored
            } else {
                return null;
            }
        }
        if (str_starts_with($digits, '00')) { // international prefix written as 00
            $digits = substr($digits, 2);
            $plus = true;
        }
        if ($plus) {
            $candidate = '+'.$digits;
        } elseif (preg_match('/^09\d{9}$/', $digits)) {
            $candidate = '+98'.substr($digits, 1);
        } elseif (preg_match('/^9\d{9}$/', $digits)) {
            $candidate = '+98'.$digits;
        } elseif (preg_match('/^989\d{9}$/', $digits)) {
            $candidate = '+'.$digits;
        } else {
            return null;
        }
        if (str_starts_with($candidate, '+98')) {
            return preg_match('/^\+989\d{9}$/', $candidate) ? $candidate : null;
        }

        return preg_match('/^\+[1-9]\d{7,14}$/', $candidate) ? $candidate : null;
    }

    /** Persian and Arabic-Indic digits to ASCII; everything else unchanged. */
    public static function asciiDigits(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $out = '';
        foreach (preg_split('//u', $value, -1, PREG_SPLIT_NO_EMPTY) as $c) {
            $cp = mb_ord($c, 'UTF-8');
            if ($cp >= 0x06F0 && $cp <= 0x06F9) {
                $out .= chr(ord('0') + $cp - 0x06F0);
            } elseif ($cp >= 0x0660 && $cp <= 0x0669) {
                $out .= chr(ord('0') + $cp - 0x0660);
            } else {
                $out .= $c;
            }
        }

        return $out;
    }

    /** The last four digits, for logs that must not contain the full number. */
    public static function masked(?string $e164): string
    {
        return $e164 === null || strlen($e164) < 5 ? '****' : '****'.substr($e164, -4);
    }
}
