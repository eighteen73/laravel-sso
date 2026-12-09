# Customising eighteen73 SSO

Publish the config first (`php artisan vendor:publish --tag="sso-config"`) for any change below that edits `config/sso.php`.

## Custom user resolver

The resolver turns a Logto identity into a local user. The default, `Eighteen73\SSO\Actions\ResolveUser`:

1. finds an `sso_accounts` row by provider and Logto user ID, refreshes its tokens and claims, and returns its user;
2. otherwise requires a verified email (unless `require_verified_email` is off), finds a local user by email, and creates one if `auto_create_users` is on;
3. links the user with a new `sso_accounts` row and syncs attributes.

Write a custom resolver when created users need more than `name`, `email`, `nickname` and `password`, or when sign-in needs app rules (tenants, invitations, roles). Extend the default to keep the linking logic:

```php
namespace App\Actions;

use Eighteen73\SSO\Actions\ResolveUser;
use Illuminate\Contracts\Auth\Authenticatable;
use Laravel\Socialite\Contracts\User as ProviderUser;

class ResolveSsoUser extends ResolveUser
{
    protected function createUser(ProviderUser $ssoUser, string $userModel): Authenticatable
    {
        return $userModel::create([
            'name' => $ssoUser->getName() ?? $ssoUser->getNickname() ?? 'User',
            'email' => $ssoUser->getEmail(),
            // App-specific required columns here
        ]);
    }
}
```

`createUser()` is only called when `auto_create_users` is on.

Or implement `Eighteen73\SSO\Actions\ResolveUserContract` (`resolve(string $provider, ProviderUser $ssoUser): Authenticatable`) from scratch. A from-scratch resolver must create or update the `sso_accounts` row itself, including `refresh_token` and `validated_at`. Without that row, access revalidation and the SSO-only login policy do not apply to the user.

Register it in `config/sso.php`:

```php
'user_resolver' => App\Actions\ResolveSsoUser::class,
```

To refuse a sign-in with a message on the login page, throw `Eighteen73\SSO\Exceptions\SSOException` (or a subclass) with a user-facing message. Any other exception is reported and shown as "An unexpected error occurred during login."

The raw OIDC claims are in `$ssoUser->user` (an array). `$ssoUser->getId()` is the Logto user ID (`sub`).

## Attribute syncing

```php
'sync_attributes_on_login' => env('SSO_SYNC_ATTRIBUTES', true),

'attribute_map' => [
    // local column => claim
    'name' => 'name',
    'nickname' => 'nickname',
    'avatar_url' => 'avatar',
],
```

- Values are OIDC claim names. `avatar` means the `picture` claim; `name` falls back to `username`.
- A column is written only if it exists and is fillable. Unset claims leave the column unchanged.
- Syncing runs at sign-in and after each successful access revalidation, so app-side edits to these columns are overwritten. Profile edits belong in Logto (`route('sso.profile')`).

## Extra scopes and claims

Logto only returns some claims when their scope is requested:

```php
'scopes' => ['custom_data', 'roles'],
```

Each added scope must also be granted to the application in Logto. `php artisan sso:check` reports scopes Logto does not support.

Read claims through the `HasSsoAccounts` trait rather than querying `sso_accounts`:

```php
$user->getSsoClaims();                         // all claims from the latest SSO account
$user->getSsoClaim('custom_data.department');  // dot notation, needs 'custom_data' scope
$user->getSsoAvatar();                         // picture claim
$user->getSsoRoles();                          // Logto global roles, needs 'roles' scope
$user->hasSsoRole('admin');
$user->hasSsoAccount('logto');
```

Claims are refreshed at sign-in and at each revalidation (every `revalidate_after` minutes on the user's next request).

## SSO-only login policy

`requiresSsoLogin()` returns `true` for users linked to the current provider. The package's Filament login page refuses their password logins after verifying the password. Override it on the User model for different rules:

```php
public function requiresSsoLogin(): bool
{
    return $this->role->requiresSso();
}
```

`canUsePasswordLogin()` returns `true` by default and is not used by the package itself; apps may use it in their own login flows.

## Login request parameters

Extra OpenID Connect parameters for every sign-in redirect:

```php
'login_parameters' => ['prompt' => 'login consent'], // force re-authentication
```

With revalidation on, the package sends `prompt=consent` unless `login_parameters` sets `prompt`. Logto only issues a refresh token with `consent` in the prompt, so a `prompt` value without it leaves users without a refresh token, and they are asked to sign in again at the first revalidation.

## Access revalidation

`revalidate_after` (`SSO_REVALIDATE_AFTER`, default 10 minutes) controls how often a signed-in SSO user's access is confirmed with Logto using the refresh token. Users removed from the application's Rules in Logto are signed out on their next request after the interval. `null` turns it off, in which case access removed in Logto only takes effect at the next SSO sign-in.

## Events

Listen for these in the app:

- `Eighteen73\SSO\Events\SSOUserCreated` (`provider`, `ssoUser`, `user`): a local user was auto-created.
- `Eighteen73\SSO\Events\SSOUserResolved` (`provider`, `ssoUser`, `user`): a sign-in resolved to a local user.
- `Eighteen73\SSO\Events\SSOLoginFailed` (`provider`, `ssoUser` or null, `exception` or null): a sign-in failed.

## Login button and messages

Publish the translations to reword the button or any message:

```bash
php artisan vendor:publish --tag="sso-lang"
```

Publish the button view (`sso::login-button`) to restyle it:

```bash
php artisan vendor:publish --tag="sso-views"
```

## Custom Filament login page

A panel with its own login class keeps it. Extend the package's page to keep the SSO behaviour:

```php
use Eighteen73\SSO\Filament\Login as SsoLogin;

class Login extends SsoLogin
{
    // ...
}
```
