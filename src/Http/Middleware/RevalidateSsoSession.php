<?php

namespace Eighteen73\SSO\Http\Middleware;

use Closure;
use Eighteen73\SSO\Models\SSOAccount;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Confirms with the provider, using the stored refresh token, that a signed-in SSO user
 * still has access once every sso.revalidate_after minutes. The check is per SSO account,
 * so every session and remembered login of that user shares the result.
 */
class RevalidateSsoSession
{
    /**
     * Seconds to wait before retrying after the provider could not be reached.
     */
    protected const RETRY_AFTER = 60;

    public function handle(Request $request, Closure $next): Response
    {
        $minutes = (int) config('sso.revalidate_after');
        $user = $request->user();

        if ($minutes <= 0 || ! $user) {
            return $next($request);
        }

        $provider = config('sso.provider', 'logto');

        $account = SSOAccount::query()
            ->where('user_id', $user->getAuthIdentifier())
            ->where('provider', $provider)
            ->latest('id')
            ->first();

        // Users without an SSO account for this provider are left to the app's own rules
        if (! $account || $this->isFresh($account, $minutes)) {
            return $next($request);
        }

        if (blank($account->refresh_token)) {
            return $this->signOut($request, 'Please sign in again to continue.');
        }

        $lock = Cache::lock("sso-revalidate:{$account->getKey()}", 30);

        // Another request is already checking this account
        if (! $lock->get()) {
            return $next($request);
        }

        try {
            // Another request may have revalidated while this one waited
            $stillHasAccess = $this->isFresh($account->refresh(), $minutes) || $this->revalidate($provider, $account);
        } finally {
            $lock->release();
        }

        if (! $stillHasAccess) {
            return $this->signOut($request, 'Your account no longer has access to this application.');
        }

        return $next($request);
    }

    protected function isFresh(SSOAccount $account, int $minutes): bool
    {
        return $account->validated_at !== null && $account->validated_at->gt(now()->subMinutes($minutes));
    }

    /**
     * Returns false only when the provider refuses the refresh token. Errors that do not
     * show a loss of access, such as an outage, keep the user signed in and are retried.
     */
    protected function revalidate(string $provider, SSOAccount $account): bool
    {
        $retryKey = "sso-revalidate-retry:{$account->getKey()}";

        if (Cache::has($retryKey)) {
            return true;
        }

        $baseUrl = config("services.{$provider}.base_url");

        try {
            if (! $baseUrl) {
                throw new RuntimeException("SSO revalidation is enabled but services.{$provider}.base_url is not set.");
            }

            $response = Http::asForm()
                ->acceptJson()
                ->timeout(5)
                ->post(rtrim($baseUrl, '/').'/oidc/token', [
                    'grant_type' => 'refresh_token',
                    'refresh_token' => $account->refresh_token,
                    'client_id' => config("services.{$provider}.client_id"),
                    'client_secret' => config("services.{$provider}.client_secret"),
                ]);
        } catch (ConnectionException|RuntimeException $e) {
            report($e);
            Cache::put($retryKey, true, static::RETRY_AFTER);

            return true;
        }

        if ($response->successful()) {
            $account->update([
                'token' => $response->json('access_token', $account->token),
                'refresh_token' => $response->json('refresh_token', $account->refresh_token),
                'expires_at' => $response->json('expires_in') ? now()->addSeconds((int) $response->json('expires_in')) : $account->expires_at,
                'validated_at' => now(),
            ]);

            return true;
        }

        // invalid_grant: the grant is gone (expired, revoked). access_denied: Logto's app-level access control refused the user.
        if ($response->status() === 400 && in_array($response->json('error'), ['invalid_grant', 'access_denied'], true)) {
            $account->update(['refresh_token' => null]);

            return false;
        }

        report(new RuntimeException("SSO revalidation failed with HTTP {$response->status()}: ".$response->json('error', 'unknown error')));
        Cache::put($retryKey, true, static::RETRY_AFTER);

        return true;
    }

    protected function signOut(Request $request, string $message): Response
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect('/login')->withErrors(['sso' => $message]);
    }
}
