<?php

namespace App\Services\Identity;

use App\Models\User;
use Carbon\Carbon;

/** Creates accounts for readers who sign in without choosing a username or password. */
class AccountFactory
{
    private const ALPHABET = 'abcdefghjkmnpqrstuvwxyz23456789';

    /** A new, enabled reader with a generated username ("reader.k3m9xa"); they can change it in their profile. */
    public function create(?string $phone, ?string $email, ?string $displayName): User
    {
        $now = Carbon::now();

        $user = User::create([
            'phone' => $phone,
            'email' => $email,
            'username' => $this->uniqueUsername(),
            'display_name' => $displayName === null ? '' : mb_substr(trim($displayName), 0, 40),
            'roles' => 'USER',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return $user->refresh(); // pick up the column defaults (enabled, bio, ...)
    }

    private function uniqueUsername(): string
    {
        for ($attempt = 0; $attempt < 20; $attempt++) {
            $name = 'reader.';
            for ($i = 0; $i < 6; $i++) {
                $name .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
            }
            if (! UserLookup::usernameExists($name)) {
                return $name;
            }
        }
        throw new \RuntimeException('Could not generate a free username');
    }
}
