<?php

namespace Eighteen73\SSO\Http\Controllers;

use Eighteen73\SSO\Actions\ResolveUserContract;
use Eighteen73\SSO\Contracts\HasSsoAccounts;
use Eighteen73\SSO\Events\SSOLoginFailed;
use Eighteen73\SSO\Exceptions\InvalidTokenException;
use Eighteen73\SSO\Exceptions\ProviderErrorException;
use Eighteen73\SSO\Exceptions\SSOException;
use Eighteen73\SSO\Support\SsoSession;
use Eighteen73\SSO\Support\TokenVerifier;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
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

            return redirect(SsoSession::loginUrl())->withErrors(['sso' => __('sso::messages.not_configured')]);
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

            return redirect(SsoSession::loginUrl())->withErrors(['sso' => __('sso::messages.callback_failed')]);
        }

        // The ID token carries the provider's session ID (sid), used for global and back-channel logout
        $idToken = $ssoUser->accessTokenResponseBody['id_token'] ?? null;

        try {
            if (! is_string($idToken) || $idToken === '') {
                throw new InvalidTokenException('The provider did not return an ID token.');
            }

            $idTokenClaims = TokenVerifier::make()->verify($idToken);

            if (($idTokenClaims['sub'] ?? null) !== $ssoUser->getId()) {
                throw new InvalidTokenException('The ID token subject does not match the user.');
            }
        } catch (InvalidTokenException $e) {
            report($e);
            event(new SSOLoginFailed($provider, $ssoUser, $e));

            return redirect(SsoSession::loginUrl())->withErrors(['sso' => __('sso::messages.invalid_token')]);
        }

        /** @var ResolveUserContract $resolver */
        $resolver = app(ResolveUserContract::class);

        try {
            $user = $resolver->resolve($provider, $ssoUser);
        } catch (SSOException $e) {
            event(new SSOLoginFailed($provider, $ssoUser, $e));

            return redirect(SsoSession::loginUrl())->withErrors(['sso' => $e->getMessage()]);
        } catch (\Exception $e) {
            report($e);
            event(new SSOLoginFailed($provider, $ssoUser, $e));

            return redirect(SsoSession::loginUrl())->withErrors(['sso' => __('sso::messages.unexpected_error')]);
        }

        // No remember-me: the provider's own session keeps users signed in, so every
        // session carries a sid that back-channel logout can match
        Auth::login($user);
        SsoSession::start($request->session(), $idToken, $idTokenClaims);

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
            return redirect(SsoSession::loginUrl())->withErrors(['sso' => __('sso::messages.access_denied')]);
        }

        $message = preg_match('/^[a-z_]+$/', $error) === 1
            ? __('sso::messages.provider_error_code', ['code' => $error])
            : __('sso::messages.provider_error');

        return redirect(SsoSession::loginUrl())->withErrors(['sso' => $message]);
    }

    /**
     * Signs the user out of the application and the provider (global sign-out).
     */
    public function logout(Request $request)
    {
        $idToken = $request->session()->get(SsoSession::ID_TOKEN);

        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        $request->session()->put(SsoSession::SIGNED_OUT, true);

        if ($url = SsoSession::endSessionUrl($idToken)) {
            return redirect()->away($url);
        }

        return redirect('/');
    }

    /**
     * Sends the user to their account page at the provider, to edit their profile.
     */
    public function profile(Request $request)
    {
        $user = $request->user();

        $url = $user instanceof HasSsoAccounts
            ? $user->getSsoProfileUrl()
            : (config('sso.profile_url') ?? SsoSession::defaultProfileUrl());

        abort_unless(filled($url), 404);

        return redirect()->away($url);
    }

    /**
     * OpenID Connect Back-Channel Logout: the provider calls this when a user signs out
     * elsewhere. Matching sessions are signed out on their next request.
     */
    public function backChannelLogout(Request $request)
    {
        $logoutToken = $request->input('logout_token');

        try {
            if (! is_string($logoutToken) || $logoutToken === '') {
                throw new InvalidTokenException('The request has no logout_token.');
            }

            $claims = TokenVerifier::make()->verify($logoutToken);

            if (! array_key_exists(TokenVerifier::BACK_CHANNEL_LOGOUT_EVENT, (array) ($claims['events'] ?? []))) {
                throw new InvalidTokenException('The logout token has no back-channel logout event.');
            }

            if (array_key_exists('nonce', $claims)) {
                throw new InvalidTokenException('Logout tokens must not contain a nonce.');
            }

            if (empty($claims['sid']) && empty($claims['sub'])) {
                throw new InvalidTokenException('The logout token has neither sid nor sub.');
            }

            // Reject replays of the same token
            if (! empty($claims['jti']) && ! Cache::add('sso-logout-jti:'.hash('sha256', $claims['jti']), true, now()->addMinutes(10))) {
                throw new InvalidTokenException('The logout token has already been used.');
            }
        } catch (InvalidTokenException $e) {
            report($e);

            return response()->json(['error' => 'invalid_request'], 400)->header('Cache-Control', 'no-store');
        }

        SsoSession::endFromBackChannel($claims['sid'] ?? null, $claims['sub'] ?? null);

        return response()->noContent(200)->header('Cache-Control', 'no-store');
    }
}
