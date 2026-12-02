<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Torqie\LaravelPasswordless\Http\Controllers\LoginCodeController;
use Torqie\LaravelPasswordless\Http\Controllers\MagicLinkController;

$prefix = config('passwordless.routes.prefix', 'auth');
$middleware = config('passwordless.routes.middleware', ['web']);
$type = config('passwordless.type', 'both');
$apiOnly = (bool) config('passwordless.api_only', false);

Route::prefix($prefix)
    ->middleware($middleware)
    ->group(function () use ($type, $apiOnly) {
        if ($apiOnly) {
            Route::get('csrf', fn (Request $request) => response()->json([
                'token' => $request->session()->token(),
            ], headers: ['Cache-Control' => 'no-store']));
        }
        // -----------------------------------------------------------------------
        // Magic Link
        // -----------------------------------------------------------------------
        if (in_array($type, ['magic_link', 'both'], true)) {
            if (! $apiOnly) {
                Route::get('magic-link', [MagicLinkController::class, 'request'])
                    ->name('passwordless.magic-link.request');
            }

            Route::post('magic-link', [MagicLinkController::class, 'send'])
                ->name('passwordless.magic-link.send');

            Route::match($apiOnly ? ['POST'] : ['GET', 'HEAD'], 'magic-link/{token}', [MagicLinkController::class, 'authenticate'])
                ->name('passwordless.magic-link.authenticate')
                ->middleware('passwordless.signed');
        }

        // -----------------------------------------------------------------------
        // Login Code (OTP)
        // -----------------------------------------------------------------------
        if (in_array($type, ['login_code', 'both'], true)) {
            if (! $apiOnly) {
                Route::get('code', [LoginCodeController::class, 'request'])
                    ->name('passwordless.login-code.request');
                Route::get('code/verify', [LoginCodeController::class, 'verify'])
                    ->name('passwordless.login-code.verify');
            }

            Route::post('code', [LoginCodeController::class, 'send'])
                ->name('passwordless.login-code.send');

            Route::post('code/verify', [LoginCodeController::class, 'authenticate'])
                ->name('passwordless.login-code.authenticate');
        }
    });
