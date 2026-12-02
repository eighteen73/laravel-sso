<?php

namespace Eighteen73\SSO\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Checks the SSO configuration against the provider, and lists the URIs to register for
 * the application in Logto.
 */
class CheckCommand extends Command
{
    protected $signature = 'sso:check';

    protected $description = 'Check the SSO configuration against the identity provider';

    protected bool $failed = false;

    public function handle(): int
    {
        $provider = config('sso.provider', 'logto');
        $config = config("services.{$provider}", []);

        $this->components->info("Checking SSO provider [{$provider}]");

        foreach (['base_url', 'client_id', 'client_secret'] as $key) {
            $this->check("services.{$provider}.{$key} is set", filled($config[$key] ?? null));
        }

        if ($this->failed) {
            return self::FAILURE;
        }

        $issuer = rtrim($config['base_url'], '/').'/oidc';
        $scopes = $this->scopes();
        $parameters = $this->loginParameters();

        $discovery = $this->discovery($issuer);

        if ($discovery !== null) {
            $this->check('Issuer matches the base URL', ($discovery['issuer'] ?? null) === $issuer, $discovery['issuer'] ?? 'missing');

            $unsupported = array_diff($scopes, $discovery['scopes_supported'] ?? []);
            $this->check('Requested scopes are supported', $unsupported === [], implode(', ', $unsupported));

            $this->check('Back-channel logout with sid is supported', ($discovery['backchannel_logout_session_supported'] ?? false) === true);
        }

        $this->checkAuthorisation($issuer, $config, $scopes, $parameters);
        $this->checkPostLogoutRedirect($issuer, $config);
        $this->checkClientCredentials($issuer, $config);

        $this->newLine();
        $this->components->info('Register these URIs for the application in Logto');
        $this->components->twoColumnDetail('Redirect URI', $config['redirect'] ?? route('sso.callback'));
        $this->components->twoColumnDetail('Post sign-out redirect URI', $config['post_logout_redirect_uri'] ?? url('/'));
        $this->components->twoColumnDetail('Back-channel logout URI (Is session required: on)', route('sso.backchannel-logout'));
        $this->components->twoColumnDetail('Permissions to grant', implode(', ', array_diff($scopes, ['openid'])));

        return $this->failed ? self::FAILURE : self::SUCCESS;
    }

    /**
     * @return array<string, mixed>|null
     */
    protected function discovery(string $issuer): ?array
    {
        try {
            $discovery = Http::acceptJson()->timeout(10)->get($issuer.'/.well-known/openid-configuration')->throw()->json();
        } catch (Throwable $e) {
            $this->check('Discovery document is reachable', false, $e->getMessage());

            return null;
        }

        $this->check('Discovery document is reachable', is_array($discovery));

        return is_array($discovery) ? $discovery : null;
    }

    /**
     * Sends an authorisation request as a sign-in would, without following the redirect.
     * Logto rejects unknown redirect URIs and disallowed scopes before showing its sign-in page.
     *
     * @param  array<string, mixed>  $config
     * @param  array<int, string>  $scopes
     * @param  array<string, mixed>  $parameters
     */
    protected function checkAuthorisation(string $issuer, array $config, array $scopes, array $parameters): void
    {
        try {
            $response = Http::withoutRedirecting()->timeout(10)->get($issuer.'/auth', [
                'client_id' => $config['client_id'],
                'redirect_uri' => $config['redirect'] ?? route('sso.callback'),
                'response_type' => 'code',
                'scope' => implode(' ', $scopes),
                'state' => 'sso-check',
                ...$parameters,
            ]);
        } catch (Throwable $e) {
            $this->check('Authorisation request is accepted', false, $e->getMessage());

            return;
        }

        $location = (string) $response->header('Location');
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

        if (! $response->redirect()) {
            $this->check('Authorisation request is accepted', false, "HTTP {$response->status()}: check the client ID and that the redirect URI is registered");

            return;
        }

        if (isset($query['error'])) {
            $this->check('Authorisation request is accepted', false, trim($query['error'].': '.($query['error_description'] ?? '')));

            return;
        }

        $this->check('Authorisation request is accepted (client, redirect URI and scopes)', true);
    }

    /**
     * Requests the end-session endpoint as a sign-out would, without an ID token. Logto
     * rejects an unregistered post sign-out redirect URI before anything else, which would
     * otherwise leave users on its error page after signing out.
     *
     * @param  array<string, mixed>  $config
     */
    protected function checkPostLogoutRedirect(string $issuer, array $config): void
    {
        $uri = $config['post_logout_redirect_uri'] ?? url('/');

        try {
            $response = Http::withoutRedirecting()->acceptJson()->timeout(10)->get($issuer.'/session/end', [
                'client_id' => $config['client_id'],
                'post_logout_redirect_uri' => $uri,
            ]);
        } catch (Throwable $e) {
            $this->check('Post sign-out redirect URI is registered', false, $e->getMessage());

            return;
        }

        $error = $response->json('error_description') ?? $response->json('error');
        $this->check('Post sign-out redirect URI is registered', $response->status() < 400, $error ? "{$error}: {$uri}" : "HTTP {$response->status()}");
    }

    /**
     * Exchanges a dummy code: Logto rejects the code (invalid_grant) only after the client
     * credentials are accepted.
     *
     * @param  array<string, mixed>  $config
     */
    protected function checkClientCredentials(string $issuer, array $config): void
    {
        try {
            $response = Http::asForm()->acceptJson()->timeout(10)->post($issuer.'/token', [
                'grant_type' => 'authorization_code',
                'code' => 'sso-check',
                'redirect_uri' => $config['redirect'] ?? route('sso.callback'),
                'client_id' => $config['client_id'],
                'client_secret' => $config['client_secret'],
            ]);
        } catch (Throwable $e) {
            $this->check('Client credentials are accepted', false, $e->getMessage());

            return;
        }

        $error = $response->json('error');
        $this->check('Client credentials are accepted', $error === 'invalid_grant', $error ?? "HTTP {$response->status()}");
    }

    /**
     * The scopes a sign-in requests, matching SSOController::login().
     *
     * @return array<int, string>
     */
    protected function scopes(): array
    {
        $scopes = ['openid', 'profile', 'email', ...config('sso.scopes', [])];

        if (config('sso.revalidate_after')) {
            $scopes[] = 'offline_access';
        }

        return array_values(array_unique($scopes));
    }

    /**
     * @return array<string, mixed>
     */
    protected function loginParameters(): array
    {
        $parameters = array_filter(config('sso.login_parameters', []), fn ($value) => $value !== null && $value !== '');

        if (config('sso.revalidate_after')) {
            $parameters['prompt'] ??= 'consent';
        }

        return $parameters;
    }

    protected function check(string $label, bool $passed, string $detail = ''): void
    {
        if (! $passed) {
            $this->failed = true;
        }

        $this->components->twoColumnDetail(
            $label,
            $passed ? '<fg=green;options=bold>OK</>' : '<fg=red;options=bold>FAIL</>'.($detail !== '' ? " <fg=gray>{$detail}</>" : ''),
        );
    }
}
