<?php

namespace App\Services\Identity;

use App\Models\User;

/** Case-insensitive account lookups (the unique indexes are on lower(email) / lower(username)). */
final class UserLookup
{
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
