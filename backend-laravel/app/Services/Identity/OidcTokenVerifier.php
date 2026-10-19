<?php

namespace App\Services\Identity;

/** Verifies an ID token for a configured provider; replaced in tests so no network is needed. */
interface OidcTokenVerifier
{
    /**
     * @param  array{id: string, issuer: string}  $provider
     * @return array<string, mixed> the verified claims (signature, issuer and expiry already checked)
     *
     * @throws InvalidOidcToken
     */
    public function decode(array $provider, string $idToken): array;
}
