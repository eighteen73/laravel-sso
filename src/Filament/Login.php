<?php

namespace Eighteen73\SSO\Filament;

use Eighteen73\SSO\Contracts\HasSsoAccounts;
use Filament\Auth\Pages\Login as BaseLogin;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Validation\ValidationException;

/**
 * Filament's login page, refusing password logins for users who must sign in through SSO
 * (see HasSsoAccounts::requiresSsoLogin()). The check runs after the password is verified,
 * so it does not reveal which accounts use SSO. Used automatically on panels that keep
 * Filament's default login page; custom login pages can extend this class.
 */
class Login extends BaseLogin
{
    protected function isUserAllowedToAccessPanel(Authenticatable $user): bool
    {
        if ($user instanceof HasSsoAccounts && $user->requiresSsoLogin()) {
            throw ValidationException::withMessages([
                'data.email' => 'This account signs in with eighteen73. Use the "Sign in with eighteen73" button instead.',
            ]);
        }

        return parent::isUserAllowedToAccessPanel($user);
    }
}
