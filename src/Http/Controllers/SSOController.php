<?php

namespace Eighteen73\SSO\Http\Controllers;

use Eighteen73\SSO\Actions\ResolveUserContract;
use Eighteen73\SSO\Events\SSOLoginFailed;
use Eighteen73\SSO\Exceptions\ProviderErrorException;
use Eighteen73\SSO\Exceptions\SSOException;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Laravel\Socialite\Facades\Socialite;

class SSOController extends Controller
{
    public function login()
    {
        $provider = config('sso.provider', 'logto');
        $loginParameters = array_filter(
            config('sso.login_parameters', []),
            fn ($value) => $value !== null && $value !== ''
        );

        try {
            $driver = Socialite::driver($provider);

            $scopes = config('sso.scopes', []);

            // Revalidation needs a refresh token, which Logto only issues for offline_access with prompt=consent
            if (config('sso.revalidate_after')) {
                $scopes[] = 'offline_access';
                $loginParameters['prompt'] ??= 'consent';
            }

            if ($scopes = array_values(array_unique($scopes))) {
                $driver->scopes($scopes);
            }

            if ($loginParameters !== []) {
                $driver->with($loginParameters);
            }

            return $driver->redirect();
        } catch (\InvalidArgumentException $e) {
            // Missing provider configuration (e.g. LOGTO_BASE_URL) or an unknown driver
            report($e);
            event(new SSOLoginFailed($provider, null, $e));

            return redirect('/login')->withErrors(['sso' => 'Single sign-on is not configured correctly.']);
        }
    }

    public function callback(Request $request)
    {
        $provider = config('sso.provider', 'logto');

        if ($request->filled('error')) {
            return $this->providerError($provider, $request);
        }

        try {
            $ssoUser = Socialite::driver($provider)->user();
        } catch (\Exception $e) {
            report($e);
            event(new SSOLoginFailed($provider, null, $e));

            return redirect('/login')->withErrors(['sso' => 'Authentication failed or was cancelled.']);
        }

        // Store the ID token for global logout
        if (! empty($ssoUser->accessTokenResponseBody['id_token'])) {
            session()->put('sso_id_token', $ssoUser->accessTokenResponseBody['id_token']);
        }

        /** @var ResolveUserContract $resolver */
        $resolver = app(ResolveUserContract::class);

        try {
            $user = $resolver->resolve($provider, $ssoUser);
        } catch (SSOException $e) {
            event(new SSOLoginFailed($provider, $ssoUser, $e));

            return redirect('/login')->withErrors(['sso' => $e->getMessage()]);
        } catch (\Exception $e) {
            report($e);
            event(new SSOLoginFailed($provider, $ssoUser, $e));

            return redirect('/login')->withErrors(['sso' => 'An unexpected error occurred during login.']);
        }

        Auth::login($user, config('sso.remember', false));

        return redirect()->intended(config('sso.redirect_path', '/'));
    }

    /**
     * Handle an OAuth error response (RFC 6749 section 4.1.2.1). Only the error code is shown,
     * as anyone can link to the callback with their own error_description; the full detail is logged.
     */
    protected function providerError(string $provider, Request $request)
    {
        $error = Str::limit((string) $request->string('error'), 64, '');
        $description = Str::limit((string) $request->string('error_description'), 500);

        $e = new ProviderErrorException(trim("SSO provider returned [{$error}]: {$description}", ': '));

        report($e);
        event(new SSOLoginFailed($provider, null, $e));

        if ($error === 'access_denied') {
            return redirect('/login')->withErrors(['sso' => 'Your account does not have access to this application. If you think it should, contact an administrator.']);
        }

        $code = preg_match('/^[a-z_]+$/', $error) === 1 ? " ({$error})" : '';

        return redirect('/login')->withErrors(['sso' => "Sign-in was cancelled or refused by the identity provider{$code}."]);
    }

    public function logout(Request $request)
    {
        $provider = config('sso.provider', 'logto');
        $idToken = session('sso_id_token');

        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        $baseUrl = config("services.{$provider}.base_url");

        if ($idToken && $baseUrl) {
            return redirect()->away(rtrim($baseUrl, '/').'/oidc/session/end?'.http_build_query([
                'id_token_hint' => $idToken,
                'post_logout_redirect_uri' => config("services.{$provider}.post_logout_redirect_uri"),
                'client_id' => config("services.{$provider}.client_id"),
            ]));
        }

        return redirect('/');
    }
}
