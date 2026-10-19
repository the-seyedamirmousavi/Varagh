<?php

namespace Tests;

final class Session
{
    public function __construct(
        public readonly string $userId,
        public readonly string $email,
        public readonly string $accessToken,
        public readonly string $refreshToken,
    ) {
    }

    public function bearer(): string
    {
        return 'Bearer '.$this->accessToken;
    }
}
