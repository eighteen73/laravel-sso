<?php

use Eighteen73\SSO\Http\Controllers\SSOController;
use Illuminate\Support\Facades\Route;

Route::middleware(config('sso.routes.middleware', ['web']))
    ->prefix(config('sso.routes.prefix', 'sso'))
    ->group(function () {
        Route::get('/login', [SSOController::class, 'login'])->name('sso.login');
        Route::get('/callback', [SSOController::class, 'callback'])->name('sso.callback');
        Route::post('/logout', [SSOController::class, 'logout'])->name('sso.logout');
        Route::get('/logout', [SSOController::class, 'logout']); // Support GET for easier testing/links, though POST is preferred
        Route::get('/profile', [SSOController::class, 'profile'])->name('sso.profile');
    });

// Called server to server by the provider, so it sits outside the web middleware (no session or CSRF)
Route::prefix(config('sso.routes.prefix', 'sso'))
    ->middleware('throttle:60,1')
    ->post('/backchannel-logout', [SSOController::class, 'backChannelLogout'])
    ->name('sso.backchannel-logout');
