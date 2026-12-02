# eighteen73 SSO

A reusable Laravel package for integrating Single Sign-On (SSO) using Laravel Socialite, with built-in support for Logto and Filament.

**Note:** This is an opinionated, internal project designed primarily to meet the requirements of eighteen73. While it is open-sourced and feedback is welcome, its development is driven by our specific needs and workflows.

## Features

- Automatic Socialite provider registration for Logto.
- Dedicated `sso_accounts` table to map SSO identities to local users.
- Optional user model helpers for SSO account relationships and login policy checks.
- Configurable user resolution with opt-in auto-creation logic.
- Automatic integration with Filament login forms via render hooks.
- Support for multiple SSO connections per user.

## Installation

You can install the package via composer:

```bash
composer require eighteen73/laravel-sso
```

You should publish the migration and the config file with:

```bash
php artisan vendor:publish --tag="sso-config"
php artisan vendor:publish --tag="sso-migrations"
```

Run the migrations:

```bash
php artisan migrate
```

Then add your Logto application's details to `.env`. Create a **Traditional Web** application in the Logto Admin Console, add `{APP_URL}/sso/callback` as a redirect URI and `{APP_URL}` as a post sign-out redirect URI.

```env
LOGTO_BASE_URL=https://auth.example.com
LOGTO_CLIENT_ID=
LOGTO_CLIENT_SECRET=
```

`LOGTO_BASE_URL` is the Logto endpoint without the trailing `/oidc`. MFA is enforced through Logto's own multi-factor auth settings rather than by this package.

## Configuration

The configuration file is located at `config/sso.php`. You can customise the following:

- `provider`: The Socialite driver to use (defaulting to `logto`).
- `auto_create_users`: Whether to create a new local user if the SSO email is not found. This is disabled by default, so unknown SSO users are rejected unless you explicitly opt into provisioning.
- `require_verified_email`: When an SSO identity is not yet linked, it is matched to (or used to create) a local user by email. This is only allowed when Logto reports `email_verified: true`. Enabled by default; set `SSO_REQUIRE_VERIFIED_EMAIL=false` to disable. Identities already linked by provider ID are unaffected.
- `scopes`: Extra scopes to request on top of `openid`, `profile` and `email`. Logto only returns some claims when their scope is requested, for example `['custom_data', 'roles']`.
- `revalidate_after`: How often, in minutes, to confirm that a signed-in SSO user still has access. See [Access Revalidation](#access-revalidation). Defaults to `10`; set `SSO_REVALIDATE_AFTER=null` to disable it.
- `redirect_path`: The path to redirect to after a successful login.
- `user_resolver`: The action class used to map SSO data to a local user.
- `filament`: Settings for Filament integration, including which panels to display the SSO button on.

## Global Logout

The package provides a `/sso/logout` route that not only logs the user out of your local Laravel application but also securely terminates their global SSO session via Logto's OIDC end-session endpoint (`/oidc/session/end`). By default, the user will be redirected back to your application's home page after logging out of Logto.

To customise the return path, set the `LOGTO_POST_LOGOUT_REDIRECT_URI` environment variable in your host application, and add the same URL to the application's post sign-out redirect URIs in Logto:

```env
LOGTO_POST_LOGOUT_REDIRECT_URI=https://your-app.com/logged-out
```

## Access Revalidation

A local session (and any "remember me" cookie) would otherwise outlive changes made in Logto, such as removing a user from an application's access rules. The package confirms access every `revalidate_after` minutes (10 by default) and signs out users who have lost it. Run `php artisan migrate` to add the `sso_accounts.validated_at` column; no other setup is needed for Filament panels.

On the panels in `sso.filament.panels`, the package:

- adds the `RevalidateSsoSession` middleware to the authenticated routes, and registers it as Livewire persistent middleware so actions on an open page are checked too;
- replaces Filament's default login page with `Eighteen73\SSO\Filament\Login`, which refuses password logins for users whose `requiresSsoLogin()` is true (by default, users linked to the current provider), so removed access cannot be bypassed with a password. The check runs after the password is verified. Panels with a custom login page keep it; extend `Eighteen73\SSO\Filament\Login` to get the same check.

Outside Filament, add `RevalidateSsoSession` to your authenticated routes yourself.

How it works:

- Logins request `offline_access` with `prompt=consent` (unless `login_parameters` sets a `prompt`), as Logto only issues a refresh token when both are present. Allow `offline_access` for the application in Logto.
- On a request from a user with an SSO account whose last check is older than the interval, the middleware uses the refresh token. Logto checks the application's access rules again for refresh token requests.
- If Logto refuses the refresh token (`invalid_grant`, or `access_denied` when the user no longer matches the application's access rules), the user is signed out with a message. Users with no refresh token, such as those signed in before revalidation was enabled, are asked to sign in again.
- If Logto cannot be reached or returns another error, the user stays signed in, the error is reported, and the check is retried after a minute.
- The check is per SSO account, so all of a user's sessions share the result. Idle users are checked on their next request.
- Users without an SSO account for the current provider are not checked, and can still sign in with a password.

## Customising User Resolution

By default, the package links an SSO identity to an existing local user by matching the SSO email address. If no local user exists, login fails unless `auto_create_users` is explicitly enabled.

The built-in auto-creation path only fills common `name`, `email`, and `password` attributes. If your application requires additional columns such as `first_name`, `last_name`, `is_enabled`, `role`, tenant IDs, or any other app-specific state, create a custom action that implements `Eighteen73\SSO\Actions\ResolveUserContract` and update the `user_resolver` in your config.

You can also extend the default resolver if you only need to add behavior around the package's built-in linking logic:

```php
namespace App\Actions;

use Eighteen73\SSO\Actions\ResolveUser;
use Laravel\Socialite\Contracts\User as ProviderUser;
use Illuminate\Contracts\Auth\Authenticatable;

class CustomResolveUser extends ResolveUser
{
    public function resolve(string $provider, ProviderUser $ssoUser): Authenticatable
    {
        $user = parent::resolve($provider, $ssoUser);

        // Add your custom logic here

        return $user;
    }
}
```

## User Model Helpers

Your application user model can opt into SSO relationship and policy helpers by using the `HasSsoAccounts` trait:

```php
namespace App\Models;

use Eighteen73\SSO\Concerns\HasSsoAccounts;
use Eighteen73\SSO\Contracts\HasSsoAccounts as HasSsoAccountsContract;
use Illuminate\Foundation\Auth\User as Authenticatable;

class User extends Authenticatable implements HasSsoAccountsContract
{
    use HasSsoAccounts;

    public function requiresSsoLogin(): bool
    {
        return $this->role->requiresSso();
    }
}
```

By default, `requiresSsoLogin()` returns `true` for users linked to the current provider (`sso.provider`), which the package's Filament login page uses to refuse their password logins. `canUsePasswordLogin()` returns `true`. Override either in your application when roles, tenants, or other local rules need different behaviour.

### User Profile Management URL

The trait also provides a `getSsoProfileUrl(?string $provider = null)` method that returns a link to the user's external SSO account profile page. Logto has no standard profile page, so this returns `null` unless you set `profile_url` in `config/sso.php` or `SSO_PROFILE_URL` in your `.env` file:

```php
// Returns the configured sso.profile_url, or null
$profileUrl = $user->getSsoProfileUrl();
```

### SSO User Details & Attribute Syncing

The package automatically captures all raw OpenID Connect (OIDC) claims returned by Logto / Socialite on every login and stores them as JSON in the `sso_accounts.claims` column.

#### Accessing Claims via HasSsoAccounts Trait
```php
// Retrieve all raw claims returned during the last login
$claims = $user->getSsoClaims();

// Retrieve a specific claim (e.g. nickname, locale, or Logto custom data)
// custom_data is only returned when 'custom_data' is in sso.scopes
$department = $user->getSsoClaim('custom_data.department');

// Get the user's avatar URL
$avatar = $user->getSsoAvatar();

// Logto global roles (requires 'roles' in sso.scopes)
$roles = $user->getSsoRoles();
$isAdmin = $user->hasSsoRole('admin');
```

Claims are a snapshot taken at login. Changes made in Logto (such as removing a role or changing a nickname) are not seen until the user next signs in through SSO. Loss of access to the application is handled separately by [Access Revalidation](#access-revalidation).

#### Automatic Attribute Syncing
By default, the package syncs SSO claims to matching columns on your local `User` model on login: `name` (the full display name), `nickname` (the short name) and `avatar_url`. Columns that do not exist are skipped, and claims that are not set (Logto omits empty profile values) leave the column unchanged. Given and family name are not used. You can configure this in `config/sso.php`:

```php
'sync_attributes_on_login' => env('SSO_SYNC_ATTRIBUTES', true),

'attribute_map' => [
    'name'       => 'name',
    'nickname'   => 'nickname',
    'avatar_url' => 'avatar',
],
```

In Logto, set the short name as `nickname` in the user's profile.

## Upgrading from the Zitadel version

This release replaces Zitadel with Logto and is not backwards compatible. The last Zitadel release is tagged `zitadel-final`.

- `socialiteproviders/zitadel` is replaced by `socialiteproviders/logto`, and the provider name changes from `zitadel` to `logto`.
- `ZITADEL_*` environment variables are replaced by `LOGTO_*`, and `services.zitadel` by `services.logto`.
- The `sso.zitadel` options (`enforce_mfa`, `select_account`) are removed. Enforce MFA in Logto instead.
- `getSsoProfileUrl()` no longer builds a provider URL and returns `sso.profile_url` only.
- Unlinked identities now need a verified email to be linked by email (see `require_verified_email`).
- Run `php artisan migrate` for the new `sso_accounts.validated_at` column.
- [Access revalidation](#access-revalidation) is on by default. Existing users have no refresh token, so they are asked to sign in again once, on their first request at least `revalidate_after` minutes after their last SSO login. The application in Logto must allow `offline_access`.
- Users linked to the current provider can no longer sign in with a password on Filament panels that use the default login page.
- Logto access rules are enforced through the application's Rules tab in Logto; denied users see a message on the login page.
- The default `attribute_map` and auto-created users no longer use given or family name (`first_name`, `last_name`). They use `name` and `nickname` instead. Add the old mappings to your published config if you still need them.

## Testing

The package uses Pest for testing. You can run the tests with:

```bash
./vendor/bin/pest
```

## License

The MIT License (MIT). Please see [License File](LICENSE.md) for more information.
