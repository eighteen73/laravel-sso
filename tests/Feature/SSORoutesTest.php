<?php

use Eighteen73\SSO\Actions\ResolveUserContract;
use Eighteen73\SSO\Events\SSOLoginFailed;
use Eighteen73\SSO\Exceptions\InvalidTokenException;
use Eighteen73\SSO\Exceptions\ProviderErrorException;
use Eighteen73\SSO\Support\SsoSession;
use Eighteen73\SSO\Tests\FakeLogto;
use Eighteen73\SSO\Tests\TestUser;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\MessageBag;
use Illuminate\Support\ViewErrorBag;
use Laravel\Socialite\Contracts\User;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\InvalidStateException;
use SocialiteProviders\Manager\OAuth2\User as LogtoUser;

it('redirects to the logto authorisation endpoint on login', function () {
    config()->set('services.logto.base_url', 'https://auth.example.com');

    $response = $this->get('/sso/login');

    $response->assertRedirect();
    $redirectUrl = $response->headers->get('Location');

    expect($redirectUrl)->toStartWith('https://auth.example.com/oidc/auth?');
});

it('redirects to the socialite provider on login', function () {
    $response = $this->get('/sso/login');

    $response->assertRedirect();
    $response->assertSessionHasNoErrors();
});

it('includes configured login parameters on login redirects', function () {
    config()->set('sso.login_parameters', [
        'acr_values' => 'urn:example:mfa',
        'max_age' => 0,
        'prompt' => 'login',
    ]);

    $response = $this->get('/sso/login');

    $response->assertRedirect();

    parse_str(parse_url($response->headers->get('Location'), PHP_URL_QUERY), $query);

    expect($query)
        ->toHaveKey('acr_values', 'urn:example:mfa')
        ->toHaveKey('max_age', '0')
        ->toHaveKey('prompt', 'login');
});

it('requests configured scopes in addition to the defaults', function () {
    config()->set('sso.scopes', ['roles', 'custom_data']);

    $response = $this->get('/sso/login');

    $response->assertRedirect();

    parse_str(parse_url($response->headers->get('Location'), PHP_URL_QUERY), $query);

    expect(explode(' ', $query['scope']))
        ->toContain('openid', 'profile', 'email', 'roles', 'custom_data');
});

it('requests offline access with consent when revalidation is enabled', function () {
    config()->set('sso.revalidate_after', 10);

    $response = $this->get('/sso/login');

    parse_str(parse_url($response->headers->get('Location'), PHP_URL_QUERY), $query);

    expect(explode(' ', $query['scope']))->toContain('offline_access')
        ->and($query['prompt'])->toBe('consent');
});

it('keeps a configured prompt when revalidation is enabled', function () {
    config()->set('sso.revalidate_after', 10);
    config()->set('sso.login_parameters', ['prompt' => 'login consent']);

    $response = $this->get('/sso/login');

    parse_str(parse_url($response->headers->get('Location'), PHP_URL_QUERY), $query);

    expect($query['prompt'])->toBe('login consent');
});

it('redirects back to login when the provider base url is missing', function () {
    config()->set('services.logto.base_url', null);

    $response = $this->get('/sso/login');

    $response->assertRedirect('/login');
    $response->assertSessionHasErrors(['sso' => 'Single sign-on is not configured correctly.']);
});

it('handles callback gracefully when socialite fails', function () {
    Exceptions::fake();

    $response = $this->get('/sso/callback');

    $response->assertRedirect('/login');
    $response->assertSessionHasErrors(['sso' => 'Authentication failed or was cancelled.']);
    Exceptions::assertReported(InvalidStateException::class);
});

it('shows the provider error code and logs its description when the provider returns an error', function () {
    Exceptions::fake();
    Event::fake([SSOLoginFailed::class]);

    $response = $this->get('/sso/callback?'.http_build_query([
        'error' => 'invalid_scope',
        'error_description' => 'Visit https://evil.example to sign in',
        'state' => 'abc',
    ]));

    $response->assertRedirect('/login');
    $response->assertSessionHasErrors(['sso' => 'Sign-in was cancelled or refused by the identity provider (invalid_scope).']);
    Exceptions::assertReported(fn (ProviderErrorException $e) => str_contains($e->getMessage(), '[invalid_scope]: Visit https://evil.example to sign in'));
    Event::assertDispatched(SSOLoginFailed::class, fn (SSOLoginFailed $event) => $event->exception instanceof ProviderErrorException);
});

it('tells the user they lack access when the provider denies access', function () {
    $response = $this->get('/sso/callback?error=access_denied&error_description=Access+denied.');

    $response->assertRedirect('/login');
    $response->assertSessionHasErrors(['sso' => 'Your account does not have access to this application. If you think it should, contact an administrator.']);
});

it('sends sign-in errors to the app login route, or to sso.login_url when set', function () {
    Route::get('/sign-in', fn () => 'login')->name('login');
    Route::getRoutes()->refreshNameLookups();

    $this->get('/sso/callback?error=access_denied')
        ->assertRedirect('/sign-in')
        ->assertSessionHasErrors('sso');

    config()->set('sso.login_url', '/admin/login');

    $this->get('/sso/callback?error=access_denied')
        ->assertRedirect('/admin/login')
        ->assertSessionHasErrors('sso');
});

it('omits a non-standard provider error code from the message', function () {
    $response = $this->get('/sso/callback?error='.urlencode('Call 0800 000000'));

    $response->assertSessionHasErrors(['sso' => 'Sign-in was cancelled or refused by the identity provider.']);
});

it('shows the sso error above the login button', function () {
    session()->flash('errors', (new ViewErrorBag)->put('default', new MessageBag([
        'sso' => 'Your email address must be verified before you can sign in.',
    ])));

    expect(view('sso::login-button')->render())
        ->toContain('role="alert"')
        ->toContain('Your email address must be verified before you can sign in.');
});

/**
 * Fakes a successful provider callback for a user, returning the given ID token.
 */
function fakeCallback(TestUser $user, string $idToken, string $subject = 'logto-user-id'): void
{
    // The Logto provider returns SocialiteProviders' user, which carries the token response
    $ssoUser = new LogtoUser;
    $ssoUser->map(['id' => $subject, 'email' => $user->email, 'name' => $user->name]);
    $ssoUser->setAccessTokenResponseBody(['id_token' => $idToken]);

    $provider = Mockery::mock();
    $provider->shouldReceive('user')->once()->andReturn($ssoUser);

    Socialite::shouldReceive('driver')->with('logto')->once()->andReturn($provider);

    app()->bind(ResolveUserContract::class, fn () => new class($user) implements ResolveUserContract
    {
        public function __construct(private TestUser $user) {}

        public function resolve(string $provider, User $ssoUser): Authenticatable
        {
            return $this->user;
        }
    });
}

it('signs in with a verified id token and records the provider session without remember-me', function () {
    FakeLogto::fakeJwks();
    $user = TestUser::create(['name' => 'SSO User', 'email' => 'sso@example.com', 'password' => 'secret']);
    fakeCallback($user, FakeLogto::token(['sub' => 'logto-user-id', 'sid' => 'logto-session-1']));

    $response = $this->get('/sso/callback');

    $response->assertRedirect('/')
        ->assertCookie(SsoSession::RETURNING_COOKIE)
        ->assertCookieMissing(auth()->guard()->getRecallerName())
        ->assertSessionHas(SsoSession::SID, 'logto-session-1')
        ->assertSessionHas(SsoSession::SUB, 'logto-user-id');
    $this->assertAuthenticatedAs($user);
});

it('refuses a callback whose id token cannot be verified', function (array $claims) {
    Exceptions::fake();
    FakeLogto::fakeJwks();
    $user = TestUser::create(['name' => 'SSO User', 'email' => 'sso@example.com', 'password' => 'secret']);
    fakeCallback($user, FakeLogto::token(['sub' => 'logto-user-id', ...$claims]));

    $this->get('/sso/callback')
        ->assertRedirect('/login')
        ->assertSessionHasErrors(['sso' => 'Your sign-in could not be verified. Please try again.']);

    $this->assertGuest();
    Exceptions::assertReported(InvalidTokenException::class);
})->with([
    'another application' => [['aud' => 'another-client']],
    'another issuer' => [['iss' => 'https://evil.example/oidc']],
    'expired' => [['exp' => time() - 3600]],
    'another user' => [['sub' => 'someone-else']],
]);

it('logs out the user and redirects to the provider logout url if id token is present', function () {
    config()->set('services.logto.base_url', 'https://auth.example.com');
    config()->set('services.logto.post_logout_redirect_uri', 'https://myapp.com');
    config()->set('services.logto.client_id', 'client-123');

    $user = TestUser::create([
        'name' => 'Test User',
        'email' => 'test@example.com',
        'password' => 'secret',
    ]);

    $this->actingAs($user)
        ->withSession(['sso_id_token' => 'dummy_id_token']);

    $response = $this->get('/sso/logout');

    $response->assertRedirect();
    $this->assertGuest();

    $redirectUrl = $response->headers->get('Location');
    expect($redirectUrl)->toStartWith('https://auth.example.com/oidc/session/end?');

    parse_str(parse_url($redirectUrl, PHP_URL_QUERY), $query);

    expect($query)
        ->toHaveKey('id_token_hint', 'dummy_id_token')
        ->toHaveKey('post_logout_redirect_uri', 'https://myapp.com')
        ->toHaveKey('client_id', 'client-123');
});

it('logs out the user and redirects home if no id token is present', function () {
    $user = TestUser::create([
        'name' => 'Test User 2',
        'email' => 'test2@example.com',
        'password' => 'secret',
    ]);

    $this->actingAs($user);

    $response = $this->get('/sso/logout');

    $response->assertRedirect('/');
    $this->assertGuest();
});
