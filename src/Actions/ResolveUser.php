<?php

namespace Eighteen73\SSO\Actions;

use Eighteen73\SSO\Events\SSOUserCreated;
use Eighteen73\SSO\Events\SSOUserResolved;
use Eighteen73\SSO\Exceptions\UnverifiedEmailException;
use Eighteen73\SSO\Exceptions\UserNotFoundException;
use Eighteen73\SSO\Models\SSOAccount;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Laravel\Socialite\Contracts\User as ProviderUser;

class ResolveUser implements ResolveUserContract
{
    public function resolve(string $provider, ProviderUser $ssoUser): Authenticatable
    {
        $socialAccount = SSOAccount::where('provider', $provider)
            ->where('provider_id', $ssoUser->getId())
            ->first();

        if ($socialAccount) {
            $this->updateTokens($socialAccount, $ssoUser);
            $user = $socialAccount->user;

            $this->syncUserAttributes($user, $ssoUser);
            event(new SSOUserResolved($provider, $ssoUser, $user));

            return $user;
        }

        if (config('sso.require_verified_email', true) && ! $this->hasVerifiedEmail($ssoUser)) {
            throw new UnverifiedEmailException('Your email address must be verified before you can sign in.');
        }

        $userModel = config('auth.providers.users.model', User::class);
        $user = $userModel::where('email', $ssoUser->getEmail())->first();

        if (! $user) {
            if (! config('sso.auto_create_users', true)) {
                throw new UserNotFoundException('User not found and auto-creation is disabled.');
            }

            $user = $this->createUser($ssoUser, $userModel);
            event(new SSOUserCreated($provider, $ssoUser, $user));
        }

        $this->linkUser($user, $provider, $ssoUser);
        $this->syncUserAttributes($user, $ssoUser);

        event(new SSOUserResolved($provider, $ssoUser, $user));

        return $user;
    }

    protected function hasVerifiedEmail(ProviderUser $ssoUser): bool
    {
        $rawClaims = is_array($ssoUser->user ?? null) ? $ssoUser->user : [];

        return ($rawClaims['email_verified'] ?? false) === true;
    }

    protected function createUser(ProviderUser $ssoUser, string $userModel): Authenticatable
    {
        $rawClaims = is_array($ssoUser->user) ? $ssoUser->user : [];

        $data = [
            'email' => $ssoUser->getEmail(),
            'password' => Hash::make(Str::random(32)),
        ];

        $name = $ssoUser->getName() ?? $ssoUser->getNickname() ?? 'User';
        $data['name'] = $name;
        $data['first_name'] = $rawClaims['given_name'] ?? Str::before($name, ' ');
        $data['last_name'] = $rawClaims['family_name'] ?? Str::after($name, ' ');

        $model = new $userModel;
        $table = $model->getTable();

        $filtered = [];
        foreach ($data as $key => $val) {
            if (Schema::hasColumn($table, $key)) {
                $filtered[$key] = $val;
            }
        }

        return $userModel::create($filtered);
    }

    protected function linkUser(Authenticatable $user, string $provider, ProviderUser $ssoUser): void
    {
        SSOAccount::create([
            'user_id' => $user->getAuthIdentifier(),
            'provider' => $provider,
            'provider_id' => $ssoUser->getId(),
            'token' => $ssoUser->token,
            'refresh_token' => $ssoUser->refreshToken,
            'expires_at' => ! empty($ssoUser->expiresIn) ? now()->addSeconds($ssoUser->expiresIn) : null,
            'claims' => is_array($ssoUser->user) ? $ssoUser->user : null,
            'validated_at' => now(),
        ]);
    }

    protected function updateTokens(SSOAccount $socialAccount, ProviderUser $ssoUser): void
    {
        $socialAccount->update([
            'token' => $ssoUser->token,
            'refresh_token' => $ssoUser->refreshToken,
            'expires_at' => ! empty($ssoUser->expiresIn) ? now()->addSeconds($ssoUser->expiresIn) : $socialAccount->expires_at,
            'claims' => is_array($ssoUser->user) ? $ssoUser->user : $socialAccount->claims,
            'validated_at' => now(),
        ]);
    }

    protected function syncUserAttributes(Authenticatable $user, ProviderUser $ssoUser): void
    {
        if (! config('sso.sync_attributes_on_login', true)) {
            return;
        }

        $attributeMap = config('sso.attribute_map', []);
        if (empty($attributeMap)) {
            return;
        }

        $rawClaims = is_array($ssoUser->user) ? $ssoUser->user : [];
        $updates = [];
        $table = $user->getTable();

        foreach ($attributeMap as $column => $claimKey) {
            if (! Schema::hasColumn($table, $column) || ! $user->isFillable($column)) {
                continue;
            }

            $value = match ($claimKey) {
                'avatar' => $ssoUser->getAvatar() ?? ($rawClaims['picture'] ?? null),
                'email' => $ssoUser->getEmail(),
                'name' => $ssoUser->getName() ?? $ssoUser->getNickname(),
                default => $rawClaims[$claimKey] ?? null,
            };

            if ($value !== null && $user->{$column} !== $value) {
                $updates[$column] = $value;
            }
        }

        if (! empty($updates)) {
            $user->fill($updates)->save();
        }
    }
}
