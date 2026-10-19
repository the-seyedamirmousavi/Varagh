<?php

namespace App\Services\Security;

/**
 * Password hashing. BCrypt silently ignores bytes past 72, which would truncate long or non-Latin
 * passwords, so the password is first reduced with SHA-256 (base64, hence no NUL bytes): full entropy
 * is kept and the BCrypt input has a fixed length.
 */
class PasswordService
{
    private ?string $dummyHash = null;

    public function hash(string $password): string
    {
        return password_hash(self::prehash($password), PASSWORD_BCRYPT, ['cost' => $this->cost()]);
    }

    /** Verified against a dummy hash when the account is unknown, so timing does not reveal which e-mails exist. */
    public function matches(string $password, ?string $storedHash): bool
    {
        $this->dummyHash ??= $this->hash('not-a-real-password');

        return password_verify(self::prehash($password), $storedHash ?? $this->dummyHash) && $storedHash !== null;
    }

    private function cost(): int
    {
        return max(4, (int) config('varagh.security.bcrypt_rounds'));
    }

    private static function prehash(string $password): string
    {
        return base64_encode(hash('sha256', $password, true));
    }
}
