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
        'provider' => 'zitadel',
        'provider_id' => 'zitadel-user-id',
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
        'provider' => 'zitadel',
        'provider_id' => 'zitadel-user-id',
    ]);

    expect($user->hasSsoAccount('zitadel'))->toBeTrue()
        ->and($user->hasSsoAccount('github'))->toBeFalse();
});

it('defaults to permissive sso and password login policy', function () {
    $user = new TestUser;

    expect($user->requiresSsoLogin())->toBeFalse()
        ->and($user->canUsePasswordLogin())->toBeTrue();
});

it('allows applications to override sso login requirements without changing password login default', function () {
    $user = new SsoRequiredTestUser;

    expect($user->requiresSsoLogin())->toBeTrue()
        ->and($user->canUsePasswordLogin())->toBeTrue();
});

it('resolves the default zitadel profile url using sso base url config', function () {
    config(['sso.config.base_url' => 'https://auth.example.com']);

    $user = new TestUser;

    expect($user->getSsoProfileUrl())->toBe('https://auth.example.com/ui/console/users/me')
        ->and($user->getSsoProfileUrl('zitadel'))->toBe('https://auth.example.com/ui/console/users/me');
});

it('prefers explicit profile_url config when set', function () {
    config([
        'sso.profile_url' => 'https://custom-profile.example.com',
        'sso.config.base_url' => 'https://auth.example.com',
    ]);

    $user = new TestUser;

    expect($user->getSsoProfileUrl())->toBe('https://custom-profile.example.com');
});

it('returns null for sso profile url when base url is missing or provider is unknown', function () {
    config(['sso.config.base_url' => null]);

    $user = new TestUser;

    expect($user->getSsoProfileUrl())->toBeNull()
        ->and($user->getSsoProfileUrl('unknown-provider'))->toBeNull();
});
