<?php

namespace Eighteen73\SSO\Concerns;

use Eighteen73\SSO\Models\SSOAccount;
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

    public function requiresSsoLogin(): bool
    {
        return false;
    }

    public function canUsePasswordLogin(): bool
    {
        return true;
    }

    public function getSsoProfileUrl(?string $provider = null): ?string
    {
        if ($customUrl = config('sso.profile_url')) {
            return $customUrl;
        }

        $provider = $provider ?? config('sso.provider', 'zitadel');

        if ($provider === 'zitadel') {
            $baseUrl = config('sso.config.base_url') ?? config('services.zitadel.base_url');

            return $baseUrl ? rtrim($baseUrl, '/').'/ui/console/users/me' : null;
        }

        return null;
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
}
