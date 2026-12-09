<?php

namespace Eighteen73\SSO\Support;

use Filament\Facades\Filament;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\Route;
use Throwable;

/**
 * Session state for SSO sign-ins: the provider's session ID (sid) and ID token, the
 * "returning SSO user" cookie, and sessions ended by back-channel logout.
 */
class SsoSession
{
    public const ID_TOKEN = 'sso_id_token';

    public const SID = 'sso_sid';

    public const SUB = 'sso_sub';

    public const SIGNED_IN_AT = 'sso_signed_in_at';

    /**
     * Set after a sign-out so the login page does not send the user straight back to the provider.
     */
    public const SIGNED_OUT = 'sso_signed_out';

    /**
     * Records that this browser last signed in through SSO. Holds no personal data.
     */
    public const RETURNING_COOKIE = 'sso_returning';

    /**
     * Stores the verified ID token claims for a new SSO sign-in.
     *
     * @param  array<string, mixed>  $claims
     */
    public static function start(Session $session, string $idToken, array $claims): void
    {
        $session->put([
            static::ID_TOKEN => $idToken,
            static::SID => $claims['sid'] ?? null,
            static::SUB => $claims['sub'] ?? null,
            static::SIGNED_IN_AT => now()->getTimestamp(),
        ]);

        Cookie::queue(static::RETURNING_COOKIE, '1', 60 * 24 * 365);
    }

    /**
     * The provider's end-session URL for an ID token, or null when the provider cannot be signed out of.
     */
    public static function endSessionUrl(?string $idToken): ?string
    {
        $provider = config('sso.provider', 'logto');
        $baseUrl = config("services.{$provider}.base_url");

        if (! $idToken || ! $baseUrl) {
            return null;
        }

        return rtrim($baseUrl, '/').'/oidc/session/end?'.http_build_query([
            'id_token_hint' => $idToken,
            'post_logout_redirect_uri' => config("services.{$provider}.post_logout_redirect_uri"),
            'client_id' => config("services.{$provider}.client_id"),
        ]);
    }

    /**
     * The provider's account page (Logto's Account Center), used when sso.profile_url is not set.
     */
    public static function defaultProfileUrl(): ?string
    {
        $baseUrl = config('services.'.config('sso.provider', 'logto').'.base_url');

        return $baseUrl ? rtrim($baseUrl, '/').'/account' : null;
    }

    /**
     * Where SSO errors and forced sign-outs are sent: sso.login_url if set, otherwise the
     * app's 'login' route, otherwise the current or default Filament panel's login page,
     * otherwise /login.
     */
    public static function loginUrl(): string
    {
        if (filled($url = config('sso.login_url'))) {
            return $url;
        }

        if (Route::has('login')) {
            return route('login');
        }

        if (class_exists(Filament::class) && config('sso.filament.enabled', true)) {
            try {
                $url = Filament::getCurrentOrDefaultPanel()?->getLoginUrl();
            } catch (Throwable) {
                // No default panel is registered
                $url = null;
            }

            if (filled($url)) {
                return $url;
            }
        }

        return '/login';
    }

    /**
     * Records a back-channel logout. With a sid, only sessions from that provider session end;
     * without one, every session of the subject started before now ends.
     */
    public static function endFromBackChannel(?string $sid, ?string $sub): void
    {
        $ttl = now()->addMinutes((int) config('session.lifetime', 120) + 60);

        if ($sid) {
            Cache::put(static::cacheKey('sid', $sid), true, $ttl);
        } elseif ($sub) {
            Cache::put(static::cacheKey('sub', $sub), now()->getTimestamp(), $ttl);
        }
    }

    public static function wasEndedByBackChannel(Session $session): bool
    {
        if (($sid = $session->get(static::SID)) && Cache::has(static::cacheKey('sid', $sid))) {
            return true;
        }

        $sub = $session->get(static::SUB);
        $endedAt = $sub ? Cache::get(static::cacheKey('sub', $sub)) : null;

        return $endedAt !== null && (int) $session->get(static::SIGNED_IN_AT, 0) <= (int) $endedAt;
    }

    protected static function cacheKey(string $type, string $value): string
    {
        return 'sso-ended-'.$type.':'.config('sso.provider', 'logto').':'.hash('sha256', $value);
    }
}
