<?php

use Eighteen73\SSO\Exceptions\InvalidTokenException;
use Eighteen73\SSO\Support\TokenVerifier;
use Eighteen73\SSO\Tests\FakeLogto;
use Firebase\JWT\JWT;

beforeEach(function () {
    FakeLogto::fakeJwks();
});

it('verifies tokens signed by a key whose JWK does not name its algorithm', function () {
    $claims = TokenVerifier::make()->verify(FakeLogto::rsaToken(['sub' => 'logto-user-id']));

    expect($claims['sub'])->toBe('logto-user-id');
});

it('rejects a token whose header names an algorithm the key type cannot use', function () {
    $token = JWT::encode([
        'iss' => FakeLogto::ISSUER,
        'aud' => FakeLogto::CLIENT_ID,
        'sub' => 'logto-user-id',
        'exp' => time() + 3600,
    ], str_repeat('forged-secret-', 4), 'HS256', FakeLogto::RSA_KEY_ID);

    TokenVerifier::make()->verify($token);
})->throws(InvalidTokenException::class);
