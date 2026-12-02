<?php

namespace Eighteen73\SSO\Tests;

use Firebase\JWT\JWT;
use Illuminate\Support\Facades\Http;

/**
 * Signs tokens with throwaway keys and serves their JWKS, as Logto would: an ES384 key that
 * names its algorithm and an RSA key that does not.
 */
class FakeLogto
{
    public const ISSUER = 'https://auth.example.com/oidc';

    public const CLIENT_ID = 'test-client';

    public const KEY_ID = 'test-key';

    public const RSA_KEY_ID = 'test-rsa-key';

    /**
     * @var array{private: string, jwk: array<string, string>}|null
     */
    private static ?array $key = null;

    /**
     * @var array{private: string, jwk: array<string, string>}|null
     */
    private static ?array $rsaKey = null;

    public static function fakeJwks(): void
    {
        Http::fake(['auth.example.com/oidc/jwks' => Http::response(['keys' => [self::rsaKey()['jwk'], self::key()['jwk']]])]);
    }

    /**
     * @param  array<string, mixed>  $claims
     */
    public static function token(array $claims = []): string
    {
        return JWT::encode([
            'iss' => self::ISSUER,
            'aud' => self::CLIENT_ID,
            'iat' => time(),
            'exp' => time() + 3600,
            ...$claims,
        ], self::key()['private'], 'ES384', self::KEY_ID);
    }

    /**
     * Sign with the RSA key, whose JWK has no "alg".
     *
     * @param  array<string, mixed>  $claims
     */
    public static function rsaToken(array $claims = []): string
    {
        return JWT::encode([
            'iss' => self::ISSUER,
            'aud' => self::CLIENT_ID,
            'iat' => time(),
            'exp' => time() + 3600,
            ...$claims,
        ], self::rsaKey()['private'], 'RS256', self::RSA_KEY_ID);
    }

    /**
     * @return array{private: string, jwk: array<string, string>}
     */
    private static function key(): array
    {
        if (self::$key !== null) {
            return self::$key;
        }

        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'secp384r1']);
        openssl_pkey_export($key, $privatePem);
        $details = openssl_pkey_get_details($key)['ec'];

        $encode = fn (string $coordinate): string => rtrim(strtr(base64_encode(str_pad($coordinate, 48, "\0", STR_PAD_LEFT)), '+/', '-_'), '=');

        return self::$key = [
            'private' => $privatePem,
            'jwk' => [
                'kty' => 'EC',
                'crv' => 'P-384',
                'alg' => 'ES384',
                'use' => 'sig',
                'kid' => self::KEY_ID,
                'x' => $encode($details['x']),
                'y' => $encode($details['y']),
            ],
        ];
    }

    /**
     * @return array{private: string, jwk: array<string, string>}
     */
    private static function rsaKey(): array
    {
        if (self::$rsaKey !== null) {
            return self::$rsaKey;
        }

        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
        openssl_pkey_export($key, $privatePem);
        $details = openssl_pkey_get_details($key)['rsa'];

        $encode = fn (string $value): string => rtrim(strtr(base64_encode($value), '+/', '-_'), '=');

        return self::$rsaKey = [
            'private' => $privatePem,
            'jwk' => [
                'kty' => 'RSA',
                'use' => 'sig',
                'kid' => self::RSA_KEY_ID,
                'n' => $encode($details['n']),
                'e' => $encode($details['e']),
            ],
        ];
    }
}
