<?php

use Eighteen73\SSO\Actions\ResolveUser;

return [
    /*
     |--------------------------------------------------------------------------
     | Default Provider
     |--------------------------------------------------------------------------
     |
     | The default Socialite provider to use for SSO authentication.
     |
     */
    'provider' => 'logto',

    /*
     |--------------------------------------------------------------------------
     | User Auto-Creation
     |--------------------------------------------------------------------------
     |
     | By default, SSO users must already exist in the local database and
     | will be linked by email on first login. Enable this only when your
     | user model can be created with the package's default attributes, or
     | provide a custom user resolver for app-specific required fields.
     |
     */
    'auto_create_users' => false,

    /*
     |--------------------------------------------------------------------------
     | Require Verified Email
     |--------------------------------------------------------------------------
     |
     | When an SSO identity is not yet linked, it is matched to (or used to
     | create) a local user by email. With this enabled, that only happens if
     | the provider's email_verified claim is true. Identities already linked
     | by provider ID are unaffected.
     |
     */
    'require_verified_email' => env('SSO_REQUIRE_VERIFIED_EMAIL', true),

    /*
     |--------------------------------------------------------------------------
     | Attribute Syncing
     |--------------------------------------------------------------------------
     |
     | Automatically sync fields from the SSO provider to the local user model on
     | login. Keys are local model column names, values are OIDC claims or
     | Socialite getters ('name', 'nickname', 'avatar', 'email', etc.). 'name' is
     | the full display name and 'nickname' the short name. If a target column
     | does not exist on the user model, it will be skipped.
     |
     */
    'sync_attributes_on_login' => env('SSO_SYNC_ATTRIBUTES', true),

    'attribute_map' => [
        'name' => 'name',
        'nickname' => 'nickname',
        'avatar_url' => 'avatar',
    ],

    /*
     |--------------------------------------------------------------------------
     | Redirect Path
     |--------------------------------------------------------------------------
     |
     | The path to redirect the user to after a successful SSO login.
     |
     */
    'redirect_path' => '/',

    /*
     |--------------------------------------------------------------------------
     | Login URL
     |--------------------------------------------------------------------------
     |
     | Where SSO errors and forced sign-outs send the user, with the error
     | message flashed. When null, it is the app's 'login' route if defined,
     | otherwise the Filament panel's login page, otherwise /login.
     |
     */
    'login_url' => env('SSO_LOGIN_URL'),

    /*
     |--------------------------------------------------------------------------
     | Profile URL
     |--------------------------------------------------------------------------
     |
     | Where route('sso.profile') sends users to manage their SSO account. When
     | null, it is Logto's Account Center ({LOGTO_BASE_URL}/account).
     |
     */
    'profile_url' => env('SSO_PROFILE_URL'),

    /*
     |--------------------------------------------------------------------------
     | Login Parameters
     |--------------------------------------------------------------------------
     |
     | Extra OpenID Connect authorisation request parameters to send on every
     | SSO login redirect. For example, ['prompt' => 'login'] forces users to
     | re-authenticate. Enforce MFA in Logto's sign-in experience instead.
     |
     */
    'login_parameters' => [],

    /*
     |--------------------------------------------------------------------------
     | Additional Scopes
     |--------------------------------------------------------------------------
     |
     | Extra scopes to request on top of the provider defaults (openid, profile
     | and email). Logto only returns some claims when their scope is requested,
     | for example 'custom_data', 'roles' or 'phone'.
     |
     */
    'scopes' => [],

    /*
     |--------------------------------------------------------------------------
     | Access Revalidation
     |--------------------------------------------------------------------------
     |
     | How often, in minutes, to confirm with the provider that a signed-in SSO
     | user still has access, using a refresh token. The RevalidateSsoSession
     | middleware is added to Filament panels automatically. Logins also
     | request offline_access. Users whose access was removed are signed out
     | on their next request after the interval. Null disables revalidation.
     |
     */
    'revalidate_after' => env('SSO_REVALIDATE_AFTER', 10),

    /*
     |--------------------------------------------------------------------------
     | User Resolver Action
     |--------------------------------------------------------------------------
     |
     | The action class responsible for resolving a local user from the SSO data.
     | Must implement Eighteen73\SSO\Actions\ResolveUserContract.
     |
     */
    'user_resolver' => ResolveUser::class,

    /*
     |--------------------------------------------------------------------------
     | Filament Integration
     |--------------------------------------------------------------------------
     |
     | Configure how the SSO login button integrates with Filament panels.
     | Set 'panels' to ['*'] to show on all panels, or an array of panel IDs.
     |
     */
    'filament' => [
        'enabled' => true,
        'panels' => ['*'],
    ],

    /*
     |--------------------------------------------------------------------------
     | Route Configuration
     |--------------------------------------------------------------------------
     |
     | Configure the routes used for SSO authentication.
     |
     */
    'routes' => [
        'prefix' => 'sso',
        'middleware' => ['web'],
    ],

    /*
     |--------------------------------------------------------------------------
     | Logto Configuration
     |--------------------------------------------------------------------------
     |
     | The configuration for the Logto Socialite provider. This will be
     | automatically merged into the 'services' configuration if it
     | is missing from the host application's services.php file. The base
     | URL excludes the trailing /oidc (e.g. https://auth.example.com).
     |
     */
    'config' => [
        'client_id' => env('LOGTO_CLIENT_ID'),
        'client_secret' => env('LOGTO_CLIENT_SECRET'),
        'redirect' => env('LOGTO_REDIRECT_URI', env('APP_URL').'/sso/callback'),
        'base_url' => env('LOGTO_BASE_URL'),
        'post_logout_redirect_uri' => env('LOGTO_POST_LOGOUT_REDIRECT_URI', env('APP_URL')),
    ],
];
