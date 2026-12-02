<?php

namespace Eighteen73\SSO\Filament;

use Eighteen73\SSO\Contracts\HasSsoAccounts;
use Eighteen73\SSO\Support\SsoSession;
use Filament\Auth\Http\Responses\Contracts\LoginResponse;
use Filament\Auth\Pages\Login as BaseLogin;
use Filament\Facades\Filament;
use Filament\Support\Components\Attributes\Exposed;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Validation\ValidationException;

/**
 * Filament's login page with SSO behaviour:
 * - browsers that last signed in through SSO go straight to the provider, which signs the
 *   user in silently while its session lasts (add ?password=1 to show the form instead);
 * - password logins are refused for users who must sign in through SSO
 *   (see HasSsoAccounts::requiresSsoLogin()), after the password is verified so it does
 *   not reveal which accounts use SSO.
 *
 * Used automatically on panels that keep Filament's default login page; custom login pages
 * can extend this class.
 */
class Login extends BaseLogin
{
    public function mount(): void
    {
        parent::mount();

        if ($this->shouldRedirectToSso()) {
            $this->redirect(route('sso.login'));
        }
    }

    #[Exposed]
    public function authenticate(): ?LoginResponse
    {
        $response = parent::authenticate();

        // A successful password login: this browser is no longer a returning SSO user
        if ($response && Filament::auth()->check()) {
            Cookie::queue(Cookie::forget(SsoSession::RETURNING_COOKIE));
        }

        return $response;
    }

    /**
     * Never after a sign-out or when showing an SSO error, so the page cannot loop
     * back to the provider.
     */
    protected function shouldRedirectToSso(): bool
    {
        $request = request();
        $justSignedOut = session()->pull(SsoSession::SIGNED_OUT, false);

        return ! Filament::auth()->check()
            && ! $justSignedOut
            && filled($request->cookie(SsoSession::RETURNING_COOKIE))
            && ! $request->boolean('password')
            && ! session('errors')?->has('sso');
    }

    protected function isUserAllowedToAccessPanel(Authenticatable $user): bool
    {
        if ($user instanceof HasSsoAccounts && $user->requiresSsoLogin()) {
            throw ValidationException::withMessages([
                'data.email' => __('sso::messages.password_login_refused'),
            ]);
        }

        return parent::isUserAllowedToAccessPanel($user);
    }
}
