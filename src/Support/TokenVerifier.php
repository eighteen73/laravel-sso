<?php

namespace Eighteen73\SSO\Support;

use Eighteen73\SSO\Exceptions\InvalidTokenException;
use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Verifies JWTs issued by the provider (ID tokens and back-channel logout tokens) against
 * its published signing keys, issuer and the application's client ID.
 */
class TokenVerifier
{
    public const BACK_CHANNEL_LOGOUT_EVENT = 'http://schemas.openid.net/event/backchannel-logout';

    /**
     * Allowed clock difference, in seconds, when checking exp, iat and nbf.
     */
    protected const LEEWAY = 60;

    /**
     * How long, in seconds, to cache the provider's signing keys.
     */
    protected const KEYS_TTL = 3600;

    /**
     * Signature algorithms each JWK key type can verify, used when a key does not name its own.
     *
     * @var array<string, list<string>>
     */
    protected const KEY_TYPE_ALGORITHMS = [
        'RSA' => ['RS256', 'RS384', 'RS512'],
        'EC' => ['ES256', 'ES256K', 'ES384'],
        'OKP' => ['EdDSA'],
    ];

    public function __construct(protected string $provider) {}

    public static function make(): self
    {
        return new self(config('sso.provider', 'logto'));
    }

    /**
     * @return array<string, mixed>
     *
     * @throws InvalidTokenException
     */
    public function verify(string $jwt): array
    {
        try {
            $claims = $this->decode($jwt, $this->keys());
        } catch (InvalidTokenException $e) {
            throw $e;
        } catch (Throwable) {
            // The provider may have rotated its keys since they were cached
            try {
                $claims = $this->decode($jwt, $this->keys(refresh: true));
            } catch (Throwable $e) {
                throw new InvalidTokenException('The token could not be verified: '.$e->getMessage(), previous: $e);
            }
        }

        if (($claims['iss'] ?? null) !== $this->issuer()) {
            throw new InvalidTokenException('The token was issued by an unexpected issuer.');
        }

        $audience = (array) ($claims['aud'] ?? []);
        $clientId = config("services.{$this->provider}.client_id");

        if (! $clientId || ! in_array($clientId, $audience, true)) {
            throw new InvalidTokenException('The token was issued for a different application.');
        }

        return $claims;
    }

    public function issuer(): string
    {
        $baseUrl = config("services.{$this->provider}.base_url");

        if (! $baseUrl) {
            throw new InvalidTokenException("services.{$this->provider}.base_url is not set.");
        }

        return rtrim($baseUrl, '/').'/oidc';
    }

    /**
     * @param  array<string, mixed>  $keys
     * @return array<string, mixed>
     */
    protected function decode(string $jwt, array $keys): array
    {
        $leeway = JWT::$leeway;
        JWT::$leeway = static::LEEWAY;

        try {
            return json_decode(json_encode(JWT::decode($jwt, JWK::parseKeySet($this->withAlgorithms($keys, $jwt)))), true);
        } finally {
            JWT::$leeway = $leeway;
        }
    }

    /**
     * Give the token's signing key an algorithm when the provider's JWKS omits it.
     *
     * "alg" is optional in a JWK (RFC 7517), so the token header's algorithm is used instead,
     * but only for the key named by the header's "kid" and only if that key type can verify it.
     * Other keys without an algorithm cannot verify this token, so they are left out rather
     * than making the whole key set unreadable.
     *
     * @param  array<string, mixed>  $keys
     * @return array<string, mixed>
     */
    protected function withAlgorithms(array $keys, string $jwt): array
    {
        if (! is_array($keys['keys'] ?? null)) {
            return $keys;
        }

        $header = json_decode(JWT::urlsafeB64Decode(explode('.', $jwt)[0]), true);
        $algorithm = is_array($header) ? ($header['alg'] ?? null) : null;
        $keyId = is_array($header) ? ($header['kid'] ?? null) : null;

        $usableKeys = [];

        foreach ($keys['keys'] as $key) {
            if (! is_array($key) || isset($key['alg'])) {
                $usableKeys[] = $key;

                continue;
            }

            $isTokenKey = is_string($keyId) && ($key['kid'] ?? null) === $keyId;

            if ($isTokenKey && in_array($algorithm, static::KEY_TYPE_ALGORITHMS[$key['kty'] ?? ''] ?? [], true)) {
                $usableKeys[] = [...$key, 'alg' => $algorithm];
            }
        }

        $keys['keys'] = $usableKeys;

        return $keys;
    }

    /**
     * @return array<string, mixed>
     */
    protected function keys(bool $refresh = false): array
    {
        $cacheKey = "sso-jwks:{$this->provider}";

        if ($refresh) {
            Cache::forget($cacheKey);
        }

        return Cache::remember($cacheKey, static::KEYS_TTL, fn (): array => Http::acceptJson()
            ->timeout(5)
            ->get($this->issuer().'/jwks')
            ->throw()
            ->json());
    }
}
