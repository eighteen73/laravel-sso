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
    'provider' => 'zitadel',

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
     | Attribute Syncing
     |--------------------------------------------------------------------------
     |
     | Automatically sync fields from the SSO provider to the local user model on
     | login. Keys are local model column names, values are OIDC claims or
     | Socialite getters ('avatar', 'email', 'given_name', 'family_name', etc.).
     | If a target column does not exist on the user model, it will be skipped.
     |
     */
    'sync_attributes_on_login' => env('SSO_SYNC_ATTRIBUTES', true),

    'attribute_map' => [
        'first_name' => 'given_name',
        'last_name' => 'family_name',
        'name' => 'name',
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
     | Remember Users
     |--------------------------------------------------------------------------
     |
     | Set this to true to issue Laravel's persistent "remember me" cookie
     | after a successful SSO login. The user model must have a remember_token
     | column, as provided by Laravel's default users migration.
     |
     */

    'remember' => false,

    /*
     |--------------------------------------------------------------------------
     | Profile URL
     |--------------------------------------------------------------------------
     |
     | The URL where users can manage their SSO account profile. If set to null,
     | the package will automatically build a default profile URL based on the
     | active Socialite provider (e.g. Zitadel console profile management).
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
     | re-authenticate. Provider-specific MFA parameters can also be set here.
     |
     */
    'login_parameters' => [],

    /*
     |--------------------------------------------------------------------------
     | Zitadel Options
     |--------------------------------------------------------------------------
     |
     | Zitadel-specific login behaviour. MFA enforcement verifies that Zitadel's
     | ID token includes the "mfa" authentication method reference. Enable Force
     | MFA in Zitadel's login policy so users are prompted before returning here.
     | Account selection sends prompt=select_account on every login redirect.
     |
     */
    'zitadel' => [
        'enforce_mfa' => env('ZITADEL_ENFORCE_MFA', false),
        'select_account' => env('ZITADEL_SELECT_ACCOUNT', false),
    ],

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
     | Zitadel Configuration
     |--------------------------------------------------------------------------
     |
     | The configuration for the Zitadel Socialite provider. This will be
     | automatically merged into the 'services' configuration if it
     | is missing from the host application's services.php file.
     |
     */
    'config' => [
        'client_id' => env('ZITADEL_CLIENT_ID'),
        'client_secret' => env('ZITADEL_CLIENT_SECRET'),
        'redirect' => env('ZITADEL_REDIRECT_URI', env('APP_URL').'/sso/callback'),
        'base_url' => env('ZITADEL_BASE_URL'),
        'post_logout_redirect_uri' => env('ZITADEL_POST_LOGOUT_REDIRECT_URI', env('APP_URL')),
    ],
];
