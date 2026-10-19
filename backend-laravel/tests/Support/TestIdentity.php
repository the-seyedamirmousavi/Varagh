<?php

namespace Tests\Support;

use App\Services\Identity\InvalidOidcToken;
use App\Services\Identity\OidcTokenVerifier;
use App\Services\Sms\SmsException;
use App\Services\Sms\SmsSender;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Throwable;

/**
 * Test doubles for the two outside systems the sign-in features talk to: the SMS gateway (codes are
 * captured instead of sent) and the OpenID Connect provider (tokens are signed with a throw-away RSA key
 * that the verifier trusts, so no network is involved).
 */
class TestIdentity implements SmsSender, OidcTokenVerifier
{
    public const ISSUER = 'https://idp.test';

    /** @var array<string, string> */
    public static array $codes = [];

    public static bool $smsDown = false;

    private static ?array $keys = null;

    public static function lastCode(string $e164): ?string
    {
        return self::$codes[$e164] ?? null;
    }

    public function sendCode(string $phone, string $code): void
    {
        if (self::$smsDown) {
            throw new SmsException('gateway down');
        }
        self::$codes[$phone] = $code;
    }

    private static function keys(): array
    {
        if (self::$keys === null) {
            $options = ['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA];
            // PHP on Windows has no default openssl.cnf; use the one shipped next to php.exe when needed.
            foreach ([getenv('OPENSSL_CONF') ?: '', dirname(PHP_BINARY).'/extras/ssl/openssl.cnf'] as $conf) {
                if ($conf !== '' && is_file($conf)) {
                    $options['config'] = $conf;
                    break;
                }
            }
            $res = openssl_pkey_new($options);
            openssl_pkey_export($res, $private, null, $options);
            self::$keys = ['private' => $private, 'public' => openssl_pkey_get_details($res)['key']];
        }

        return self::$keys;
    }

    /** An ID token signed by the test provider; [$claims] may override or add anything. */
    public static function idToken(string $subject, ?string $email, bool $emailVerified, string $audience, array $claims = []): string
    {
        $payload = ['iss' => self::ISSUER, 'sub' => $subject, 'aud' => $audience, 'iat' => time(), 'exp' => time() + 300];
        if ($email !== null) {
            $payload['email'] = $email;
            $payload['email_verified'] = $emailVerified;
        }

        return JWT::encode($claims + $payload, self::keys()['private'], 'RS256');
    }

    public function decode(array $provider, string $idToken): array
    {
        try {
            JWT::$leeway = 30;
            $claims = (array) JWT::decode($idToken, new Key(self::keys()['public'], 'RS256'));
        } catch (Throwable $e) {
            throw new InvalidOidcToken(class_basename($e));
        }
        if (($claims['iss'] ?? null) !== $provider['issuer']) {
            throw new InvalidOidcToken('issuer');
        }

        return $claims;
    }
}
