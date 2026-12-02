<?php

namespace Eighteen73\SSO;

use Eighteen73\SSO\Actions\ResolveUserContract;
use Eighteen73\SSO\Console\CheckCommand;
use Eighteen73\SSO\Filament\Login;
use Eighteen73\SSO\Filament\LogoutResponse;
use Eighteen73\SSO\Http\Middleware\RevalidateSsoSession;
use Filament\Auth\Http\Responses\Contracts\LogoutResponse as LogoutResponseContract;
use Filament\Auth\Pages\Login as FilamentLogin;
use Filament\Facades\Filament;
use Filament\PanelRegistry;
use Filament\Support\Facades\FilamentView;
use Filament\View\PanelsRenderHook;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Livewire\Livewire;
use SocialiteProviders\Logto\Provider;
use SocialiteProviders\Manager\SocialiteWasCalled;

class SSOServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/sso.php', 'sso');

        $this->app->bind(ResolveUserContract::class, config('sso.user_resolver'));

        // Panels are built lazily when the registry is first resolved, so configure them then
        if (class_exists(PanelRegistry::class)) {
            $this->app->afterResolving(PanelRegistry::class, function (PanelRegistry $registry): void {
                $this->configureFilamentPanels($registry);
            });
        }
    }

    public function boot(): void
    {
        $this->loadRoutesFrom(__DIR__.'/../routes/web.php');
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        $this->loadViewsFrom(__DIR__.'/../resources/views', 'sso');
        $this->loadTranslationsFrom(__DIR__.'/../lang', 'sso');

        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__.'/../config/sso.php' => config_path('sso.php'),
            ], 'sso-config');

            $this->publishes([
                __DIR__.'/../resources/views' => resource_path('views/vendor/sso'),
            ], 'sso-views');

            $this->publishes([
                __DIR__.'/../lang' => $this->app->langPath('vendor/sso'),
            ], 'sso-lang');

            $this->commands([CheckCommand::class]);
        }

        // Automatically inject the logto config if it's missing from the host app
        if (! config()->has('services.logto')) {
            config(['services.logto' => config('sso.config')]);
        }

        Event::listen(function (SocialiteWasCalled $event) {
            $event->extendSocialite('logto', Provider::class);
        });

        $this->registerFilamentIntegration();
    }

    /**
     * Adds session checks (back-channel logout and access revalidation) and the SSO-aware
     * login page to the configured panels. Panels with a custom login page keep it; it can
     * extend Eighteen73\SSO\Filament\Login.
     */
    protected function configureFilamentPanels(PanelRegistry $registry): void
    {
        if (! config('sso.filament.enabled', true)) {
            return;
        }

        $panelIds = config('sso.filament.panels', ['*']);

        foreach ($registry->all() as $panel) {
            if ($panelIds !== ['*'] && ! in_array($panel->getId(), $panelIds, true)) {
                continue;
            }

            $panel->authMiddleware([RevalidateSsoSession::class]);

            if ($panel->hasLogin() && $panel->getLoginRouteAction() === FilamentLogin::class) {
                $panel->login(Login::class);
                Livewire::component(Login::class);
            }
        }

        // Re-applied on Livewire requests from pages that used it, so actions are checked too
        Livewire::addPersistentMiddleware([RevalidateSsoSession::class]);
    }

    protected function registerFilamentIntegration(): void
    {
        if (! class_exists(Filament::class) || ! config('sso.filament.enabled', true)) {
            return;
        }

        // Filament's sign-out stays app-only, but the login page must not bounce straight back to the provider
        $this->app->bind(LogoutResponseContract::class, LogoutResponse::class);

        $panels = config('sso.filament.panels', ['*']);

        if ($panels === ['*']) {
            FilamentView::registerRenderHook(
                PanelsRenderHook::AUTH_LOGIN_FORM_AFTER,
                fn (): View => view('sso::login-button')
            );
        } else {
            FilamentView::registerRenderHook(
                PanelsRenderHook::AUTH_LOGIN_FORM_AFTER,
                fn (): View => view('sso::login-button'),
                $panels
            );
        }
    }
}
