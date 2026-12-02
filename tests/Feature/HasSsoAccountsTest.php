<?php

use Eighteen73\SSO\Models\SSOAccount;
use Eighteen73\SSO\Tests\SsoRequiredTestUser;
use Eighteen73\SSO\Tests\TestUser;
use Illuminate\Database\Eloquent\Relations\HasMany;

it('provides an sso accounts relationship', function () {
    $user = TestUser::create([
        'name' => 'Test User',
        'email' => 'test@example.com',
        'password' => 'secret',
    ]);

    expect($user->ssoAccounts())->toBeInstanceOf(HasMany::class);
});

it('knows whether any sso account is linked', function () {
    $user = TestUser::create([
        'name' => 'Test User',
        'email' => 'test@example.com',
        'password' => 'secret',
    ]);

    expect($user->hasSsoAccount())->toBeFalse();

    SSOAccount::create([
        'user_id' => $user->getAuthIdentifier(),
        'provider' => 'logto',
        'provider_id' => 'logto-user-id',
    ]);

    expect($user->hasSsoAccount())->toBeTrue();
});

it('can check sso accounts for a specific provider', function () {
    $user = TestUser::create([
        'name' => 'Test User',
        'email' => 'test@example.com',
        'password' => 'secret',
    ]);

    SSOAccount::create([
        'user_id' => $user->getAuthIdentifier(),
        'provider' => 'logto',
        'provider_id' => 'logto-user-id',
    ]);

    expect($user->hasSsoAccount('logto'))->toBeTrue()
        ->and($user->hasSsoAccount('github'))->toBeFalse();
});

it('requires sso login only for users linked to the current provider', function () {
    $user = TestUser::create([
        'name' => 'Test User',
        'email' => 'test@example.com',
        'password' => 'secret',
    ]);

    expect($user->requiresSsoLogin())->toBeFalse();

    SSOAccount::create([
        'user_id' => $user->getAuthIdentifier(),
        'provider' => 'zitadel',
        'provider_id' => 'old-user-id',
    ]);

    expect($user->requiresSsoLogin())->toBeFalse();

    SSOAccount::create([
        'user_id' => $user->getAuthIdentifier(),
        'provider' => 'logto',
        'provider_id' => 'logto-user-id',
    ]);

    expect($user->requiresSsoLogin())->toBeTrue()
        ->and($user->canUsePasswordLogin())->toBeTrue();
});

it('allows applications to override sso login requirements without changing password login default', function () {
    $user = new SsoRequiredTestUser;

    expect($user->requiresSsoLogin())->toBeTrue()
        ->and($user->canUsePasswordLogin())->toBeTrue();
});

it('uses the configured profile_url', function () {
    config([
        'sso.profile_url' => 'https://custom-profile.example.com',
        'sso.config.base_url' => 'https://auth.example.com',
    ]);

    $user = new TestUser;

    expect($user->getSsoProfileUrl())->toBe('https://custom-profile.example.com');
});

it('defaults the sso profile url to the provider account page', function () {
    config(['sso.profile_url' => null, 'services.logto.base_url' => 'https://auth.example.com/']);

    expect((new TestUser)->getSsoProfileUrl())->toBe('https://auth.example.com/account');
});

it('redirects to the sso profile url', function () {
    config(['sso.profile_url' => null, 'services.logto.base_url' => 'https://auth.example.com']);

    $this->actingAs(TestUser::create(['name' => 'Test User', 'email' => 'test@example.com', 'password' => 'secret']))
        ->get(route('sso.profile'))
        ->assertRedirect('https://auth.example.com/account');
});
