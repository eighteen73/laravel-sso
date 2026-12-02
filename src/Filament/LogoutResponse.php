<?php

namespace Eighteen73\SSO\Filament;

use Eighteen73\SSO\Support\SsoSession;
use Filament\Auth\Http\Responses\LogoutResponse as BaseLogoutResponse;
use Illuminate\Http\RedirectResponse;
use Livewire\Features\SupportRedirects\Redirector;

/**
 * Filament's sign-out ends only the app session, leaving the provider session alone (as
 * signing out of a site that uses "Sign in with Google" does). It marks the new session as
 * just signed out, so the login page shows the form rather than sending the user straight
 * back to the provider. route('sso.logout') remains available to sign out everywhere.
 */
class LogoutResponse extends BaseLogoutResponse
{
    public function toResponse($request): RedirectResponse|Redirector
    {
        $request->session()->put(SsoSession::SIGNED_OUT, true);

        return parent::toResponse($request);
    }
}
