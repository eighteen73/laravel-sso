<?php

use Eighteen73\SSO\Http\Middleware\RevalidateSsoSession;
use Eighteen73\SSO\Models\SSOAccount;
use Eighteen73\SSO\Tests\TestUser;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;

beforeEach(function () {
    config()->set('sso.revalidate_after', 10);
    config()->set('services.logto.base_url', 'https://auth.example.com');

    Route::middleware(['web', RevalidateSsoSession::class])->get('/protected', fn () => 'ok');

    $this->user = TestUser::create([
        'name' => 'Test User',
        'email' => 'test@example.com',
        'password' => 'secret',
    ]);
});

function ssoAccount(TestUser $user, array $attributes = []): SSOAccount
{
    return SSOAccount::create([
        'user_id' => $user->id,
        'provider' => 'logto',
        'provider_id' => 'logto-123',
        'token' => 'old-access-token',
        'refresh_token' => 'old-refresh-token',
        'validated_at' => now()->subMinutes(11),
        ...$attributes,
    ]);
}

it('does not check users without an sso account', function () {
    Http::fake();

    $this->actingAs($this->user)->get('/protected')->assertOk();

    Http::assertNothingSent();
});

it('does not check accounts validated within the interval', function () {
    Http::fake();
    ssoAccount($this->user, ['validated_at' => now()->subMinutes(9)]);

    $this->actingAs($this->user)->get('/protected')->assertOk();

    Http::assertNothingSent();
});

it('stores the rotated tokens and refreshed claims when the provider accepts the refresh token', function () {
    Http::fake([
        'auth.example.com/oidc/token' => Http::response([
            'access_token' => 'new-access-token',
            'refresh_token' => 'new-refresh-token',
            'expires_in' => 3600,
        ]),
        'auth.example.com/oidc/me' => Http::response(['sub' => 'logto-123', 'name' => 'Renamed User', 'nickname' => 'Ren']),
    ]);
    $account = ssoAccount($this->user);

    $this->actingAs($this->user)->get('/protected')->assertOk();

    Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/oidc/token')
        && $request['grant_type'] === 'refresh_token'
        && $request['refresh_token'] === 'old-refresh-token');
    Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/oidc/me')
        && $request->hasHeader('Authorization', 'Bearer new-access-token'));

    $account->refresh();
    expect($account->token)->toBe('new-access-token')
        ->and($account->refresh_token)->toBe('new-refresh-token')
        ->and($account->validated_at->gt(now()->subMinute()))->toBeTrue()
        ->and($account->claims)->toMatchArray(['name' => 'Renamed User', 'nickname' => 'Ren'])
        ->and($this->user->refresh()->name)->toBe('Renamed User');
});

it('keeps the stored claims when the userinfo response belongs to someone else', function () {
    Exceptions::fake();
    Http::fake([
        'auth.example.com/oidc/token' => Http::response(['access_token' => 'new-access-token', 'expires_in' => 3600]),
        'auth.example.com/oidc/me' => Http::response(['sub' => 'someone-else', 'name' => 'Intruder']),
    ]);
    $account = ssoAccount($this->user, ['claims' => ['sub' => 'logto-123', 'name' => 'Test User']]);

    $this->actingAs($this->user)->get('/protected')->assertOk();

    expect($account->refresh()->claims)->toBe(['sub' => 'logto-123', 'name' => 'Test User'])
        ->and($this->user->refresh()->name)->toBe('Test User');
});

it('signs the user out when the provider refuses the refresh token', function (string $error) {
    Http::fake(['auth.example.com/oidc/token' => Http::response(['error' => $error], 400)]);
    $account = ssoAccount($this->user);

    $this->actingAs($this->user)->get('/protected')
        ->assertRedirect('/login')
        ->assertSessionHasErrors(['sso' => 'Your account no longer has access to this application.']);

    $this->assertGuest();
    expect($account->refresh()->refresh_token)->toBeNull();
})->with([
    'grant revoked or expired' => 'invalid_grant',
    'app access control denied' => 'access_denied',
]);

it('asks the user to sign in again when there is no refresh token', function () {
    Http::fake();
    ssoAccount($this->user, ['refresh_token' => null]);

    $this->actingAs($this->user)->get('/protected')
        ->assertRedirect('/login')
        ->assertSessionHasErrors(['sso' => 'Please sign in again to continue.']);

    $this->assertGuest();
    Http::assertNothingSent();
});

it('keeps the user signed in and backs off when the provider fails', function () {
    Exceptions::fake();
    Http::fake(['auth.example.com/oidc/token' => Http::response('Bad Gateway', 502)]);
    ssoAccount($this->user);

    $this->actingAs($this->user)->get('/protected')->assertOk();
    $this->actingAs($this->user)->get('/protected')->assertOk();

    $this->assertAuthenticatedAs($this->user);
    Http::assertSentCount(1);
    Exceptions::assertReported(RuntimeException::class);
});
