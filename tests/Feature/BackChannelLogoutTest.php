<?php

use Eighteen73\SSO\Exceptions\InvalidTokenException;
use Eighteen73\SSO\Http\Middleware\RevalidateSsoSession;
use Eighteen73\SSO\Support\SsoSession;
use Eighteen73\SSO\Support\TokenVerifier;
use Eighteen73\SSO\Tests\FakeLogto;
use Eighteen73\SSO\Tests\TestUser;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Route;

beforeEach(function () {
    FakeLogto::fakeJwks();

    Route::middleware(['web', RevalidateSsoSession::class])->get('/protected', fn () => 'ok');

    $this->user = TestUser::create(['name' => 'Test User', 'email' => 'test@example.com', 'password' => 'secret']);
});

/**
 * @param  array<string, mixed>  $claims
 */
function logoutToken(array $claims = []): string
{
    return FakeLogto::token([
        'sub' => 'logto-user-id',
        'sid' => 'logto-session-1',
        'jti' => bin2hex(random_bytes(8)),
        'events' => [TokenVerifier::BACK_CHANNEL_LOGOUT_EVENT => new stdClass],
        ...$claims,
    ]);
}

function ssoSession(string $sid = 'logto-session-1'): array
{
    return [
        SsoSession::SID => $sid,
        SsoSession::SUB => 'logto-user-id',
        SsoSession::SIGNED_IN_AT => now()->subMinute()->getTimestamp(),
    ];
}

it('signs out only the session the provider ended', function () {
    $this->post('/sso/backchannel-logout', ['logout_token' => logoutToken()])->assertOk();

    $this->actingAs($this->user)->withSession(ssoSession('logto-session-1'))->get('/protected')
        ->assertRedirect('/login')
        ->assertSessionHasErrors(['sso' => 'You have been signed out.']);
    $this->assertGuest();

    $this->actingAs($this->user)->withSession(ssoSession('logto-session-2'))->get('/protected')->assertOk();
});

it('signs out every earlier session of the user when the token has no sid', function () {
    $this->post('/sso/backchannel-logout', ['logout_token' => logoutToken(['sid' => null])])->assertOk();

    $this->actingAs($this->user)->withSession(ssoSession('logto-session-2'))->get('/protected')
        ->assertRedirect('/login');
});

it('rejects logout tokens that are not valid back-channel logout tokens', function (array $claims) {
    Exceptions::fake();

    $this->post('/sso/backchannel-logout', ['logout_token' => logoutToken($claims)])->assertStatus(400);

    $this->actingAs($this->user)->withSession(ssoSession())->get('/protected')->assertOk();
    Exceptions::assertReported(InvalidTokenException::class);
})->with([
    'no logout event' => [['events' => ['other' => new stdClass]]],
    'with a nonce' => [['nonce' => 'abc']],
    'another application' => [['aud' => 'another-client']],
    'no sid or sub' => [['sid' => null, 'sub' => null]],
]);

it('rejects a replayed logout token', function () {
    Exceptions::fake();
    $token = logoutToken();

    $this->post('/sso/backchannel-logout', ['logout_token' => $token])->assertOk();
    $this->post('/sso/backchannel-logout', ['logout_token' => $token])->assertStatus(400);
});
