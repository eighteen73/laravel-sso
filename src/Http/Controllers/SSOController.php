<?php

namespace Eighteen73\SSO\Http\Controllers;

use Eighteen73\SSO\Actions\ResolveUserContract;
use Eighteen73\SSO\Events\SSOLoginFailed;
use Eighteen73\SSO\Exceptions\SSOException;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Auth;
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

            if ($scopes = config('sso.scopes', [])) {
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
