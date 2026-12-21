<?php

namespace App\Services\Identity;

use App\Models\User;

/** Case-insensitive account lookups (the unique indexes are on lower(email) / lower(username)). */
final class UserLookup
{
    /**
     * The account the panel means by what was typed: a mobile number (any form: 0912…, +98912…, Persian digits), an
     * e-mail address, or a username (with or without @). Null when nobody matches.
     */
    public static function find(string $who): ?User
    {
        $who = trim($who);
        if ($who === '') {
            return null;
        }
        if (str_contains($who, '@') && ! str_starts_with($who, '@')) {
            return self::byEmail($who);
        }
        $phone = \App\Services\PhoneNumbers::normalize($who);
        if ($phone !== null && ($user = User::where('phone', $phone)->first()) !== null) {
            return $user;
        }

        return self::byUsername(ltrim($who, '@'));
    }

    public static function byEmail(string $email): ?User
    {
        return User::whereRaw('lower(email) = ?', [mb_strtolower(trim($email))])->first();
    }

    public static function byUsername(string $username): ?User
    {
        return User::whereRaw('lower(username) = ?', [mb_strtolower($username)])->first();
    }

    public static function emailExists(string $email): bool
    {
        return User::whereRaw('lower(email) = ?', [mb_strtolower(trim($email))])->exists();
    }

    public static function usernameExists(string $username): bool
    {
        return User::whereRaw('lower(username) = ?', [mb_strtolower($username)])->exists();
    }
}
