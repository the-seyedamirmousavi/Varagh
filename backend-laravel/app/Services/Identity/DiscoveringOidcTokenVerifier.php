<?php

namespace App\Services\Identity;

use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Production verifier: the provider's discovery document and signing keys are fetched over HTTPS from
 * the configured issuer and cached for an hour (and refreshed once when a token names an unknown key).
 */
class DiscoveringOidcTokenVerifier implements OidcTokenVerifier
{
    public function decode(array $provider, string $idToken): array
    {
        $header = $this->header($idToken);
        $keys = $this->keys($provider, false);
        if (isset($header['kid']) && ! array_key_exists($header['kid'], $keys)) {
            $keys = $this->keys($provider, true); // key rotation
        }
        try {
            JWT::$leeway = 30;
            $claims = (array) JWT::decode($idToken, $keys);
        } catch (Throwable $e) {
            throw new InvalidOidcToken(class_basename($e));
        }
        // Google signs some tokens with its issuer written without the scheme
        $iss = $claims['iss'] ?? null;
        if ($provider['issuer'] === 'https://accounts.google.com' && $iss === 'accounts.google.com') {
            $iss = 'https://accounts.google.com';
        }
        if ($iss !== $provider['issuer']) {
            throw new InvalidOidcToken('issuer');
        }

        return $claims;
    }

    /** @return array<string, \Firebase\JWT\Key> */
    private function keys(array $provider, bool $refresh): array
    {
        $cacheKey = 'oidc-jwks-'.sha1($provider['issuer']);
        if ($refresh) {
            Cache::forget($cacheKey);
        }
        $jwks = Cache::remember($cacheKey, 3600, function () use ($provider) {
            try {
                $issuer = rtrim($provider['issuer'], '/');
                $discovery = Http::timeout(10)->acceptJson()->get($issuer.'/.well-known/openid-configuration')->throw()->json();
                if (($discovery['issuer'] ?? null) !== $provider['issuer'] || empty($discovery['jwks_uri'])) {
                    throw new OidcProviderUnavailable('Unexpected discovery document');
                }

                return Http::timeout(10)->acceptJson()->get($discovery['jwks_uri'])->throw()->json();
            } catch (OidcProviderUnavailable $e) {
                throw $e;
            } catch (Throwable $e) {
                throw new OidcProviderUnavailable(class_basename($e));
            }
        });
        try {
            return JWK::parseKeySet($jwks, 'RS256');
        } catch (Throwable) {
            throw new OidcProviderUnavailable('Unusable key set');
        }
    }

    private function header(string $jwt): array
    {
        $parts = explode('.', $jwt);
        if (count($parts) !== 3) {
            throw new InvalidOidcToken('malformed');
        }
        $header = json_decode((string) base64_decode(strtr($parts[0], '-_', '+/')), true);

        return is_array($header) ? $header : throw new InvalidOidcToken('malformed');
    }
}
