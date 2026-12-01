<?php

use Eighteen73\SSO\Actions\ResolveUser;
use Eighteen73\SSO\Exceptions\UnverifiedEmailException;
use Eighteen73\SSO\Exceptions\UserNotFoundException;
use Eighteen73\SSO\Models\SSOAccount;
use Eighteen73\SSO\Tests\TestUser;
use Laravel\Socialite\Two\User as ProviderUser;

it('rejects a missing user by default', function () {
    $ssoUser = new ProviderUser;
    $ssoUser->map([
        'id' => 'abcde',
        'email' => 'missing@example.com',
        'name' => 'Missing User',
    ]);
    $ssoUser->setRaw(['email_verified' => true]);

    $resolver = new ResolveUser;

    expect(fn () => $resolver->resolve('logto', $ssoUser))
        ->toThrow(UserNotFoundException::class, 'User not found and auto-creation is disabled.');

    $this->assertDatabaseMissing('users', [
        'email' => 'missing@example.com',
    ]);
});

it('creates a new user and social account when auto create is true', function () {
    config()->set('sso.auto_create_users', true);

    $ssoUser = new ProviderUser;
    $ssoUser->map([
        'id' => '12345',
        'email' => 'test@example.com',
        'name' => 'Test User',
    ]);
    $ssoUser->setRaw(['email_verified' => true]);
    $ssoUser->setToken('fake-token');

    $resolver = new ResolveUser;
    $user = $resolver->resolve('logto', $ssoUser);

    expect($user)->toBeInstanceOf(TestUser::class)
        ->and($user->email)->toBe('test@example.com');

    $this->assertDatabaseHas('users', [
        'email' => 'test@example.com',
    ]);

    $this->assertDatabaseHas('sso_accounts', [
        'user_id' => $user->id,
        'provider' => 'logto',
        'provider_id' => '12345',
        'token' => 'fake-token',
    ]);
});

it('links existing user when email matches', function () {
    config()->set('sso.auto_create_users', true);

    $existingUser = TestUser::create([
        'name' => 'Existing User',
        'email' => 'existing@example.com',
        'password' => 'secret',
    ]);

    $ssoUser = new ProviderUser;
    $ssoUser->map([
        'id' => '67890',
        'email' => 'existing@example.com',
        'name' => 'Existing User SSO',
    ]);
    $ssoUser->setRaw(['email_verified' => true]);
    $ssoUser->setToken('fake-token2');

    $resolver = new ResolveUser;
    $user = $resolver->resolve('logto', $ssoUser);

    expect($user->id)->toBe($existingUser->id);

    $this->assertDatabaseHas('sso_accounts', [
        'user_id' => $existingUser->id,
        'provider' => 'logto',
        'provider_id' => '67890',
    ]);
});

it('refuses to link an existing user by an unverified email', function () {
    TestUser::create([
        'name' => 'Existing User',
        'email' => 'existing@example.com',
        'password' => 'secret',
    ]);

    $ssoUser = new ProviderUser;
    $ssoUser->map([
        'id' => 'unverified-id',
        'email' => 'existing@example.com',
        'name' => 'Attacker',
    ]);
    $ssoUser->setRaw(['email_verified' => false]);

    $resolver = new ResolveUser;

    expect(fn () => $resolver->resolve('logto', $ssoUser))
        ->toThrow(UnverifiedEmailException::class);

    $this->assertDatabaseMissing('sso_accounts', [
        'provider_id' => 'unverified-id',
    ]);
});

it('resolves an already linked identity without requiring a verified email', function () {
    $existingUser = TestUser::create([
        'name' => 'Existing User',
        'email' => 'existing@example.com',
        'password' => 'secret',
    ]);

    SSOAccount::create([
        'user_id' => $existingUser->id,
        'provider' => 'logto',
        'provider_id' => 'linked-id',
    ]);

    $ssoUser = new ProviderUser;
    $ssoUser->map([
        'id' => 'linked-id',
        'email' => 'existing@example.com',
        'name' => 'Existing User',
    ]);

    $user = (new ResolveUser)->resolve('logto', $ssoUser);

    expect($user->id)->toBe($existingUser->id);
});

it('throws exception when auto create is explicitly false and user does not exist', function () {
    config()->set('sso.auto_create_users', false);

    $ssoUser = new ProviderUser;
    $ssoUser->map([
        'id' => 'abcde',
        'email' => 'missing@example.com',
        'name' => 'Missing User',
    ]);
    $ssoUser->setRaw(['email_verified' => true]);

    $resolver = new ResolveUser;

    expect(fn () => $resolver->resolve('logto', $ssoUser))
        ->toThrow(UserNotFoundException::class, 'User not found and auto-creation is disabled.');
});

it('stores raw claims on sso_account and syncs mapped attributes to user model', function () {
    $existingUser = TestUser::create([
        'name' => 'Original Name',
        'email' => 'sync@example.com',
        'password' => 'secret',
    ]);

    $ssoUser = new ProviderUser;
    $ssoUser->map([
        'id' => 'claims-123',
        'email' => 'sync@example.com',
        'name' => 'Updated SSO Name',
        'avatar' => 'https://example.com/avatar.jpg',
    ]);
    $ssoUser->user = [
        'sub' => 'claims-123',
        'given_name' => 'Ada',
        'family_name' => 'Lovelace',
        'picture' => 'https://example.com/avatar.jpg',
        'email_verified' => true,
        'roles' => ['admin', 'editor'],
        'custom_data' => ['department' => 'Engineering'],
    ];

    $resolver = new ResolveUser;
    $user = $resolver->resolve('logto', $ssoUser);

    expect($user->name)->toBe('Updated SSO Name')
        ->and($user->getSsoClaims())->toHaveKey('given_name', 'Ada')
        ->and($user->getSsoClaim('given_name'))->toBe('Ada')
        ->and($user->getSsoAvatar())->toBe('https://example.com/avatar.jpg')
        ->and($user->getSsoClaim('custom_data'))->toBe(['department' => 'Engineering'])
        ->and($user->hasSsoRole('admin'))->toBeTrue()
        ->and($user->hasSsoRole('owner'))->toBeFalse();
});
