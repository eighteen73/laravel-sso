## eighteen73/laravel-sso

This app signs users in through Logto with eighteen73/laravel-sso. For installing, configuring or troubleshooting it, load the `eighteen73-sso-setup` skill.

- Sign-in starts at `route('sso.login')`. Do not register a Logto Socialite driver or add OAuth routes yourself.
- Users linked to Logto (`requiresSsoLogin()` on the `HasSsoAccounts` trait) must sign in through Logto. Do not add password, magic link or other sign-in paths that bypass that check.
- Sign-out through `Auth::logout()` or Filament ends only the app session. Use `route('sso.logout')` for global sign-out, as a POST form.
- Link to `route('sso.profile')` for users to edit their profile. Columns in `sso.attribute_map` are overwritten from Logto at sign-in and revalidation, so do not build app-side edit forms for them.
- Read Logto data through the trait helpers (`getSsoClaim()`, `getSsoRoles()`, `hasSsoRole()`, `getSsoAvatar()`), not by querying `sso_accounts`. Claims such as `roles` and `custom_data` need their scope in `sso.scopes`.
- MFA and who may use the app (the application's Rules) are managed in Logto, not in app code.
- Customise user matching or creation with a class implementing `Eighteen73\SSO\Actions\ResolveUserContract`, set in `sso.user_resolver`. Throw `Eighteen73\SSO\Exceptions\SSOException` to refuse a sign-in with a message.
- Routes outside Filament panels that need back-channel logout and access revalidation must use the `Eighteen73\SSO\Http\Middleware\RevalidateSsoSession` middleware.
- SSO errors are flashed under the `sso` error key. Never put Logto client secrets or tokens in code or committed files.
