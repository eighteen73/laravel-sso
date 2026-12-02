<?php

namespace Eighteen73\SSO\Concerns;

use Eighteen73\SSO\Models\SSOAccount;
use Eighteen73\SSO\Support\SsoSession;
use Illuminate\Database\Eloquent\Relations\HasMany;

trait HasSsoAccounts
{
    public function ssoAccounts(): HasMany
    {
        return $this->hasMany(SSOAccount::class, 'user_id');
    }

    public function hasSsoAccount(?string $provider = null): bool
    {
        return $this->ssoAccounts()
            ->when($provider !== null, fn ($query) => $query->where('provider', $provider))
            ->exists();
    }

    /**
     * Users linked to the current provider must sign in through it, so that access
     * removed at the provider cannot be bypassed with a password.
     */
    public function requiresSsoLogin(): bool
    {
        return $this->hasSsoAccount(config('sso.provider', 'logto'));
    }

    public function canUsePasswordLogin(): bool
    {
        return true;
    }

    /**
     * sso.profile_url, or the provider's account page ({base_url}/account) when it is not set.
     */
    public function getSsoProfileUrl(?string $provider = null): ?string
    {
        return config('sso.profile_url') ?? SsoSession::defaultProfileUrl();
    }

    public function getSsoClaims(?string $provider = null): array
    {
        $account = $this->ssoAccounts()
            ->when($provider !== null, fn ($query) => $query->where('provider', $provider))
            ->latest('id')
            ->first();

        return $account?->claims ?? [];
    }

    public function getSsoClaim(string $key, mixed $default = null, ?string $provider = null): mixed
    {
        return data_get($this->getSsoClaims($provider), $key, $default);
    }

    public function getSsoAvatar(?string $provider = null): ?string
    {
        return $this->getSsoClaim('picture', null, $provider);
    }

    public function getSsoRoles(?string $provider = null): array
    {
        $roles = $this->getSsoClaim('roles', [], $provider);

        return is_array($roles) ? array_values(array_filter($roles, 'is_string')) : [];
    }

    public function hasSsoRole(string $role, ?string $provider = null): bool
    {
        return in_array($role, $this->getSsoRoles($provider), true);
    }
}
