<?php

use App\Http\Middleware\EnsureAppIsInstalled;
use App\Http\Middleware\EnsureSiteIsOpen;
use App\Http\Middleware\SetLocale;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Exclude the Thawani webhook from CSRF verification
        $middleware->validateCsrfTokens(except: [
            'booking/payment/webhook/thawani',
            'booking/payment/callback/nbo',
            'booking/payment/callback/ccavenue',
            'shop/payment/webhook/thawani',
            'shop/payment/callback/nbo',
            'shop/payment/callback/ccavenue',
            'kiosk/*/heartbeat',
            'print-agent/*',
            'sms-agent/*',
        ]);

        // Apply locale from session on every web request
        $middleware->web(append: [
            SetLocale::class,
            EnsureAppIsInstalled::class,
            EnsureSiteIsOpen::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();
