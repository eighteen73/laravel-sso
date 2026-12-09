---
name: eighteen73-sso-setup
description: Set up, configure or troubleshoot eighteen73/laravel-sso (Logto single sign-on through Laravel Socialite, with Filament integration). Use when installing the package, adding "Sign in with eighteen73" to an app, wiring the User model, choosing how SSO users are matched or created, configuring Logto environment values, running or interpreting `php artisan sso:check`, or debugging SSO sign-in, sign-out or session errors.
---

# eighteen73 SSO setup

`eighteen73/laravel-sso` signs users in through Logto (OpenID Connect) using Laravel Socialite. It maps Logto identities to local users through an `sso_accounts` table, adds an SSO button and an SSO-aware login page to Filament panels, revalidates access with refresh tokens, and supports global and back-channel sign-out.

Work through the steps below in order. Before each step, look at the app's current state (composer.json, the User model, config, routes, panel providers) rather than assuming it. Where a step says to ask the developer, ask: these are product decisions, not implementation details.

For deeper detail, read:

- [references/customising.md](references/customising.md): custom user resolvers, attribute syncing, claims and roles, login policy, events, translations.
- [references/troubleshooting.md](references/troubleshooting.md): `sso:check` failures and login page error messages, with their causes.

## 1. Install the package

Skip this if `eighteen73/laravel-sso` is already in `composer.json`.

```bash
composer require eighteen73/laravel-sso
```

The service provider is auto-discovered. The package requires PHP 8.3+ and Laravel 12 or 13, and pulls in `laravel/socialite` and `socialiteproviders/logto`. Do not register the Logto Socialite provider yourself: the package does it.

## 2. Prepare the User model

Implement the contract and use the trait:

```php
use Eighteen73\SSO\Concerns\HasSsoAccounts;
use Eighteen73\SSO\Contracts\HasSsoAccounts as HasSsoAccountsContract;
use Illuminate\Foundation\Auth\User as Authenticatable;

class User extends Authenticatable implements HasSsoAccountsContract
{
    use HasSsoAccounts;
}
```

The contract is what makes the Filament login page refuse password sign-ins for users linked to Logto (`requiresSsoLogin()`), and what `route('sso.profile')` uses. The trait also adds the claim helpers described in the customising reference.

Attribute syncing: on every SSO sign-in and access revalidation, claims are copied to user columns set in `sso.attribute_map`. The default map is `name` (full display name), `nickname` (short name) and `avatar_url` (picture). A column is only written when it exists in the users table **and** is fillable on the model. Check both. If the developer wants `nickname` or `avatar_url` and the columns are missing, ask before adding a migration.

The `sso_accounts.user_id` column is a `foreignId` constrained to `users`, so the users table must have an unsigned big integer `id`. If it uses UUIDs or ULIDs, stop and tell the developer: the package migration will not fit as is.

## 3. Decide how SSO users map to local users

Ask the developer which of these the app needs:

- **Existing users only (default).** A first SSO sign-in is linked to the local user with the same email. Unknown users are refused with "User not found and auto-creation is disabled." Nothing to change.
- **Create users on first sign-in.** Set `auto_create_users` to `true` in the published config. The built-in creation only fills `name`, `email`, `nickname` and a random `password`, skipping columns that do not exist. If the users table has other required columns (roles, tenant IDs, flags, `first_name`/`last_name`), write a custom resolver instead. See the customising reference.

Linking by email requires Logto to report `email_verified: true` unless `SSO_REQUIRE_VERIFIED_EMAIL=false`. Do not turn this off without the developer's explicit agreement: it stops an unverified Logto email from taking over a local account.

## 4. Configuration and migrations

Publish the config only if a default needs to change (provisioning, attribute map, scopes, panels, login URL, redirect path):

```bash
php artisan vendor:publish --tag="sso-config"
```

The package's migrations load automatically. Run them:

```bash
php artisan migrate
```

## 5. Environment values

Add these to `.env.example` with empty values, and ask the developer for the real values for `.env`. Never invent a client ID or secret.

```env
LOGTO_BASE_URL=
LOGTO_CLIENT_ID=
LOGTO_CLIENT_SECRET=
```

- `LOGTO_BASE_URL` is the Logto endpoint **without** the trailing `/oidc`, for example `https://auth.example.com`.
- The redirect URI defaults to `{APP_URL}/sso/callback`, so `APP_URL` must be the exact URL the browser uses (scheme and host). Override with `LOGTO_REDIRECT_URI` only if it must differ.
- `LOGTO_POST_LOGOUT_REDIRECT_URI` (default `APP_URL`) is where global sign-out returns to.
- Optional: `SSO_LOGIN_URL`, `SSO_PROFILE_URL`, `SSO_REVALIDATE_AFTER` (minutes, default 10, `null` disables), `SSO_SYNC_ATTRIBUTES`, `SSO_REQUIRE_VERIFIED_EMAIL`.

If the app already defines `services.logto` in `config/services.php`, the package uses that instead of its own `sso.config` values.

## 6. Wire up the login page

### Filament apps

With Filament installed, panels listed in `sso.filament.panels` (default `['*']`) need no code. The package:

- adds the "Sign in with eighteen73" button after the login form, with any SSO error above it;
- swaps Filament's default login page for `Eighteen73\SSO\Filament\Login`, which sends returning SSO users straight to Logto (`?password=1` shows the form) and refuses password logins for users whose `requiresSsoLogin()` is true;
- adds `RevalidateSsoSession` to the panel's authenticated routes and to Livewire's persistent middleware.

Check each panel provider. A panel with a custom login page (`->login(SomeClass::class)`) keeps it, so that class must extend `Eighteen73\SSO\Filament\Login` instead of Filament's `Login`. To limit SSO to some panels, publish the config and list panel IDs in `sso.filament.panels`.

Sign-in errors and forced sign-outs redirect to the app's `login` named route if one exists, otherwise to the current or default panel's login page. If the app has a `login` route that is not the right place for SSO errors, set `SSO_LOGIN_URL`.

### Apps without Filament

The developer must provide the login page. On it:

- link to `route('sso.login')` for the SSO button;
- show `$errors->first('sso')`, where every SSO error is flashed.

Then:

- make sure SSO errors land on that page: give its route the name `login`, or set `SSO_LOGIN_URL`. Without either, they go to `/login`;
- add `Eighteen73\SSO\Http\Middleware\RevalidateSsoSession` to the authenticated route group (after `auth`), so back-channel logout and access revalidation take effect;
- set `sso.redirect_path` if users should land somewhere other than `/` after signing in (an intended URL takes precedence);
- if the app has its own password login, enforce `requiresSsoLogin()` there, after the password is verified, so Logto users cannot bypass Logto.

## 7. Sign-out and profile links

- Filament's sign-out, and any `Auth::logout()`, end only the app session. The user stays signed in to Logto.
- `route('sso.logout')` is global sign-out: it ends the app session and the Logto session, then returns to `LOGTO_POST_LOGOUT_REDIRECT_URI`. Ask the developer whether the app should offer it (for example a "Sign out everywhere" item). Use a POST form with `@csrf`.
- `route('sso.profile')` redirects to the user's Logto account page (`SSO_PROFILE_URL`, or Logto's Account Center at `{LOGTO_BASE_URL}/account`, which must be enabled in Logto).

## 8. Infrastructure

Back-channel logout and access revalidation store state and locks in the default cache store. That store must persist between requests and be shared by every web server: not `array`, and not `file` on a multi-server deployment. Check `CACHE_STORE` and point out any problem to the developer.

SSO sign-ins never set a remember-me cookie. Logto's own session keeps users signed in.

## 9. Check against Logto

Once the environment values are set, run:

```bash
php artisan sso:check
```

It checks the config, Logto's discovery document, the authorisation request (client ID, redirect URI, scopes), the post sign-out redirect URI and the client credentials, then lists what to register. Fix any `FAIL` lines using the troubleshooting reference.

The developer must do these steps in the Logto Admin Console. You cannot. Give them this checklist, with the values from `sso:check`:

- The application is a **Traditional Web** application.
- **Redirect URI:** `{APP_URL}/sso/callback`.
- **Post sign-out redirect URI:** `{APP_URL}`, or `LOGTO_POST_LOGOUT_REDIRECT_URI` if set.
- **Back-channel logout URI:** `{APP_URL}/sso/backchannel-logout`, with **Is session required** turned on **before** users sign in.
- **Permissions:** `profile`, `email` and `offline_access`, plus anything in `sso.scopes`.
- **Rules:** who may use the application.
- MFA is set in Logto's multi-factor settings, not in the app.

Logto cannot reach a local development site, so back-channel logout only works once deployed. Everything else works locally.

## 10. App test suites

- Users made by factories have no SSO account, so `RevalidateSsoSession` leaves them alone and `actingAs()` works as usual.
- Tests that create `Eighteen73\SSO\Models\SSOAccount` rows should set `validated_at` to `now()`, or set `sso.revalidate_after` to `null`. Otherwise the middleware calls Logto's token endpoint.
- To test SSO-only sign-in rules, assert on the redirect to the login page and on `assertSessionHasErrors('sso')`.

## Finish

Summarise for the developer what was changed in the app, which values they still need to fill in `.env`, and the Logto Admin Console checklist from step 9.
