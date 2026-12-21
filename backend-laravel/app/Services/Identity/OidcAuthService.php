<?php

namespace App\Services\Identity;

use App\Models\AuthIdentity;
use App\Models\User;
use App\Services\AuditService;
use App\Support\ApiException;
use App\Support\Geo;
use App\Support\Region;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Sign-in with an OpenID Connect provider (Google, Microsoft, Apple, Keycloak, ...). The mobile app signs
 * the reader in at the provider (authorization code + PKCE) and sends the resulting ID token here; the
 * server never trusts it blindly: signature (provider keys discovered from the issuer), issuer, expiry,
 * audience (must be one of the configured client ids), a verified e-mail address and, when the app sent
 * one, the nonce are all checked before any account is touched.
 *
 * Accounts: the pair (provider, sub) identifies a reader. A first-time sign-in with an e-mail address the
 * provider has verified joins an existing account that already has that address (so someone who
 * registered with a password can add Google later); otherwise a new account is created.
 */
class OidcAuthService
{
    public function __construct(
        private readonly OidcTokenVerifier $verifier,
        private readonly AccountFactory $accounts,
        private readonly AuthService $authService,
        private readonly AuditService $audit,
    ) {
    }

    public function signIn(string $providerId, string $idToken, ?string $nonce, ?string $userAgent): array
    {
        return $this->authService->issueFor($this->authenticate($providerId, $idToken, $nonce), $userAgent);
    }

    /** The account an ID token belongs to (made on first sign-in), with every check done; no session is issued. */
    public function authenticate(string $providerId, string $idToken, ?string $nonce): User
    {
        if (! config('varagh.auth.oidc_login_enabled')) {
            throw ApiException::notFound('LOGIN_METHOD_DISABLED', 'Sign-in with an identity provider is not available');
        }
        $provider = self::provider($providerId)
            ?? throw ApiException::notFound('UNKNOWN_PROVIDER', 'Unknown identity provider');
        $claims = $this->verify($provider, $idToken);

        if ($nonce !== null && $nonce !== '' && $nonce !== ($claims['nonce'] ?? null)) {
            throw $this->rejected();
        }
        $subject = (string) ($claims['sub'] ?? '');
        if ($subject === '') {
            throw $this->rejected();
        }
        $email = $this->verifiedEmail($claims);

        return DB::transaction(function () use ($provider, $subject, $email, $claims) {
            $identity = AuthIdentity::where('provider', $provider['id'])->where('subject', $subject)->first();
            if ($identity !== null) {
                $user = User::find($identity->user_id) ?? throw $this->rejected();
            } else {
                $user = $email === null ? null : UserLookup::byEmail($email);
                if ($user === null) {
                    $user = $this->accounts->create(null, $email, isset($claims['name']) ? (string) $claims['name'] : null);
                    $this->audit->user($user->id, 'USER_REGISTERED_OIDC', 'User', $user->id, 'provider='.$provider['id']);
                }
                AuthIdentity::create([
                    'user_id' => $user->id, 'provider' => $provider['id'], 'subject' => $subject,
                    'email' => $email, 'created_at' => Carbon::now(),
                ]);
            }
            if (! $user->enabled) {
                $user->assertAccountEnabled();
            }
            $this->rememberCountry($user, $claims);
            $this->audit->user($user->id, 'USER_LOGIN_OIDC', 'User', $user->id, 'provider='.$provider['id']);

            return $user;
        });
    }

    /**
     * The account's country, for prices and language (see Region): what the provider says (Google's locale) wins and
     * is refreshed at every sign-in; without it the phone's country, then the IP, the first time only.
     */
    private function rememberCountry(User $user, array $claims): void
    {
        $fromAccount = Region::fromClaims($claims);
        if ($fromAccount !== null) {
            $user->forceFill(['country' => $fromAccount, 'country_source' => 'ACCOUNT'])->save();

            return;
        }
        if ($user->country !== null || ! app()->bound('request')) {
            return;
        }
        $device = Region::deviceCountry(request());
        $ip = $device === null ? Geo::country(request()) : null;
        if (($country = $device ?? $ip) !== null) {
            $user->forceFill(['country' => $country, 'country_source' => $device !== null ? 'DEVICE' : 'IP'])->save();
        }
    }

    /** @return array{id: string, name: string, issuer: string, client_ids: list<string>}|null */
    public static function provider(string $id): ?array
    {
        foreach ((array) config('varagh.auth.oidc_providers') as $p) {
            if (strcasecmp((string) ($p['id'] ?? ''), $id) === 0) {
                return $p + ['name' => $p['id'], 'client_ids' => []];
            }
        }

        return null;
    }

    private function verify(array $provider, string $idToken): array
    {
        try {
            $claims = $this->verifier->decode($provider, $idToken);
        } catch (InvalidOidcToken $e) {
            Log::warning("ID token for provider {$provider['id']} was rejected: ".$e->getMessage());
            throw $this->rejected();
        } catch (OidcProviderUnavailable $e) {
            Log::warning("Identity provider {$provider['id']} could not be reached: ".$e->getMessage());
            throw new ApiException(502, 'OIDC_UNAVAILABLE', 'The identity provider is not reachable, try again shortly');
        }
        $audience = (array) ($claims['aud'] ?? []);
        if (array_intersect($audience, (array) $provider['client_ids']) === []) {
            Log::warning("ID token for provider {$provider['id']} has an unexpected audience");
            throw $this->rejected();
        }

        return $claims;
    }

    /** The e-mail claim, only if the provider says it verified it (Apple sends the boolean as a string). */
    private function verifiedEmail(array $claims): ?string
    {
        $verified = $claims['email_verified'] ?? null;
        $ok = $verified === true || (is_string($verified) && strcasecmp($verified, 'true') === 0);
        $email = isset($claims['email']) ? trim((string) $claims['email']) : '';

        return $ok && $email !== '' ? mb_strtolower($email) : null;
    }

    private function rejected(): ApiException
    {
        return ApiException::unauthorized('INVALID_ID_TOKEN', 'The sign-in could not be verified');
    }
}
