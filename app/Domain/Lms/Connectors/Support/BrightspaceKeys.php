<?php

namespace App\Domain\Lms\Connectors\Support;

use App\Models\Lms\LmsPlatform;
use Firebase\JWT\JWT;
use Illuminate\Support\Str;
use OpenSSLAsymmetricKey;

/**
 * D2L Brightspace server-to-server authentication: OAuth 2.0 client credentials with a
 * private key JWT assertion (no client secret). The private key is the platform credential
 * `private_key` (RSA, PEM); Brightspace reads the public half from the JWKS URL registered
 * with the app, which the application serves at `/lms/{platform code}/jwks.json`.
 */
final class BrightspaceKeys
{
    public static function assertion(LmsPlatform $platform, string $tokenUrl): string
    {
        $clientId = PlatformOptions::credential($platform, 'client_id');
        $now = time();

        return JWT::encode(
            ['iss' => $clientId, 'sub' => $clientId, 'aud' => $tokenUrl, 'iat' => $now, 'exp' => $now + 300, 'jti' => (string) Str::uuid()],
            self::privateKey($platform),
            'RS256',
            self::keyId($platform),
        );
    }

    /**
     * The public key as a JSON Web Key Set, or null when the platform has no usable key.
     *
     * @return array{keys: list<array<string, string>>}|null
     */
    public static function jwks(LmsPlatform $platform): ?array
    {
        $pem = $platform->credentials['private_key'] ?? null;
        $key = is_string($pem) ? openssl_pkey_get_private(self::pem($pem)) : false;
        $details = $key === false ? false : openssl_pkey_get_details($key);

        if ($details === false || ($details['type'] ?? null) !== OPENSSL_KEYTYPE_RSA) {
            return null;
        }

        return ['keys' => [[
            'kty' => 'RSA',
            'use' => 'sig',
            'alg' => 'RS256',
            'kid' => self::keyId($platform),
            'n' => self::base64Url($details['rsa']['n']),
            'e' => self::base64Url($details['rsa']['e']),
        ]]];
    }

    /**
     * `key_id` when set, otherwise derived from the public key so a new key gets a new id.
     */
    public static function keyId(LmsPlatform $platform): string
    {
        $configured = $platform->credentials['key_id'] ?? null;

        if (is_string($configured) && $configured !== '') {
            return $configured;
        }

        $details = openssl_pkey_get_details(self::privateKey($platform));

        return substr(hash('sha256', (string) ($details['key'] ?? '')), 0, 16);
    }

    /**
     * The admin form takes one line per value: a PEM pasted on one line (spaces or `\n` for the
     * line breaks) is rebuilt with its 64 character lines.
     */
    public static function pem(string $value): string
    {
        $value = trim(str_replace('\\n', "\n", $value));

        if (preg_match('/-----BEGIN ([A-Z ]+)-----(.*?)-----END \1-----/s', $value, $match) !== 1) {
            return $value;
        }

        $body = (string) preg_replace('/\s+/', '', $match[2]);

        return "-----BEGIN {$match[1]}-----\n".chunk_split($body, 64, "\n")."-----END {$match[1]}-----\n";
    }

    private static function privateKey(LmsPlatform $platform): OpenSSLAsymmetricKey
    {
        return openssl_pkey_get_private(self::pem(PlatformOptions::credential($platform, 'private_key')))
            ?: throw LmsConnectorException::configuration($platform->driver->value, 'Credential [private_key] is not a valid PEM private key.');
    }

    private static function base64Url(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }
}
