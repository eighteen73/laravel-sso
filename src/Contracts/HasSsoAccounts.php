<?php

namespace Eighteen73\SSO\Contracts;

use Illuminate\Database\Eloquent\Relations\HasMany;

interface HasSsoAccounts
{
    public function ssoAccounts(): HasMany;

    public function hasSsoAccount(?string $provider = null): bool;

    public function requiresSsoLogin(): bool;

    public function canUsePasswordLogin(): bool;

    public function getSsoProfileUrl(?string $provider = null): ?string;

    public function getSsoClaims(?string $provider = null): array;

    public function getSsoClaim(string $key, mixed $default = null, ?string $provider = null): mixed;

    public function getSsoAvatar(?string $provider = null): ?string;

    public function getSsoRoles(?string $provider = null): array;

    public function hasSsoRole(string $role, ?string $provider = null): bool;
}
