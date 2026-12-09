# Troubleshooting eighteen73 SSO

Start with `php artisan sso:check`. Most failures that are not shown there are reported to the app's exception handler, so check the log for the exception behind a login page message before changing anything.

## `sso:check` failures

| Check | Meaning and fix |
| --- | --- |
| `services.logto.base_url is set` (or `client_id`, `client_secret`) | The value is empty. Set `LOGTO_BASE_URL`, `LOGTO_CLIENT_ID` or `LOGTO_CLIENT_SECRET`. If `config/services.php` defines a `logto` entry, the package uses it instead of its own config, so that entry must have all three keys. Run `php artisan config:clear` if config is cached. |
| `Discovery document is reachable` | `{LOGTO_BASE_URL}/oidc/.well-known/openid-configuration` could not be fetched. Check the base URL and that the server can reach Logto. |
| `Issuer matches the base URL` | Logto's issuer is not `{LOGTO_BASE_URL}/oidc`. The detail shows the real issuer. Usually `LOGTO_BASE_URL` wrongly ends in `/oidc` or uses a different host. Sign-ins fail ID token verification until this passes. |
| `Requested scopes are supported` | A scope in `sso.scopes` is not offered by Logto. The detail lists it. Remove it or fix the spelling. |
| `Back-channel logout with sid is supported` | Logto's discovery document does not advertise session-based back-channel logout. Raise it with whoever runs Logto. |
| `Authorisation request is accepted` | Logto refused a sign-in request. An HTTP status in the detail usually means a wrong client ID or an unregistered redirect URI. An error code (for example `invalid_scope`) names the problem. Register `{APP_URL}/sso/callback` and grant the listed permissions in Logto. |
| `Post sign-out redirect URI is registered` | Global sign-out would end on Logto's error page. Register the URI shown in the detail as a post sign-out redirect URI. |
| `Client credentials are accepted` | The client secret (or ID) is wrong. The detail shows Logto's error, typically `invalid_client`. |

## Login page messages

These are flashed under the `sso` error key. Text comes from `lang/en/messages.php` and may have been reworded by the app.

| Message key | Text (default) | Cause |
| --- | --- | --- |
| `not_configured` | Single sign-on is not configured correctly. | The Socialite driver could not be built, usually because `LOGTO_BASE_URL` is empty. The exception is reported. |
| `callback_failed` | Authentication failed or was cancelled. | Socialite could not complete the callback. The reported exception says why. `InvalidStateException` means the session was lost between the redirect and the callback: check that `APP_URL` matches the browser's host and that the session cookie survives the round trip. A token endpoint error points at the client secret or redirect URI. |
| `invalid_token` | Your sign-in could not be verified. Please try again. | The ID token was missing or failed verification. The reported `InvalidTokenException` names the reason (signature, issuer, audience, expiry, subject). An issuer error means `LOGTO_BASE_URL` does not match Logto's issuer. |
| `access_denied` | Your account does not have access to this application... | Logto refused the user, normally because of the application's Rules in Logto. Fix it in Logto, not in the app. |
| `provider_error_code` / `provider_error` | Sign-in was cancelled or refused by the identity provider (code). | Logto returned another OAuth error. The full description is in the reported `ProviderErrorException`. |
| `unverified_email` | Your email address must be verified before you can sign in. | The identity is not yet linked and Logto did not report `email_verified: true`. Verify the email in Logto. |
| `user_not_found` | User not found and auto-creation is disabled. | No local user has that email, and `auto_create_users` is off. Create the user locally, or enable provisioning (see the customising reference). |
| `unexpected_error` | An unexpected error occurred during login. | The user resolver threw an exception that is not an `SSOException`. Common causes: migrations not run (`sso_accounts` missing), or auto-created users missing a required column. The exception is reported. |
| `password_login_refused` | This account signs in with eighteen73... | A password login on the Filament login page by a user whose `requiresSsoLogin()` is true. Expected behaviour. |
| `access_removed` | Your account no longer has access to this application. | Access revalidation: Logto refused the refresh token (`invalid_grant` or `access_denied`), for example after the user was removed from the application's Rules. |
| `sign_in_again` | Please sign in again to continue. | Access revalidation found no refresh token. Expected once for users who signed in before revalidation was enabled. If it keeps happening, `offline_access` is not granted in Logto, or `login_parameters` sets a `prompt` without `consent`. |
| `signed_out` | You have been signed out. | Back-channel logout: the user signed out of Logto elsewhere. |

## Other symptoms

- **404 after an SSO error or forced sign-out.** Errors redirect to `sso.login_url`, otherwise the `login` route, otherwise the Filament panel's login page, otherwise `/login`. Set `SSO_LOGIN_URL` to the real login page.
- **The login page goes straight to Logto.** The Filament login page does this for browsers that last signed in through SSO (`sso_returning` cookie). Add `?password=1` to show the form. It never redirects straight after a sign-out or while showing an SSO error.
- **Signing out of the app does not sign out of Logto.** Expected: app sign-out is app-only. Use `route('sso.logout')` for global sign-out.
- **Back-channel logout does nothing.**
  - Logto cannot reach local development sites.
  - The back-channel logout URI must be registered with **Is session required** on. Sessions started before it was turned on have no `sid`, so back-channel logout cannot match them.
  - The cache store must be shared and persistent (not `array`).
  - Outside Filament, `RevalidateSsoSession` must be on the authenticated routes, as it signs the session out on the next request.
- **Access removed in Logto still works in the app.** Revalidation runs every `revalidate_after` minutes on the user's next request, only for users with an SSO account for `sso.provider`, and only on routes with `RevalidateSsoSession`. Check `SSO_REVALIDATE_AFTER` is not `null`.
- **Profile fields do not update.** The column must exist, be fillable and be in `sso.attribute_map`; `SSO_SYNC_ATTRIBUTES` must not be `false`; and Logto must return the claim (some need a scope in `sso.scopes`). Logto omits empty values, which leave the column unchanged.
- **Logto is down.** Signed-in users stay signed in. Revalidation errors are reported and retried after a minute.
