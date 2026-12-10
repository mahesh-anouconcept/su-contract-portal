<?php

use Filament\Facades\Filament;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Stripe's webhook has no CSRF token: its signature over the raw body is checked by the controller.
        // ShipStation's webhook has no CSRF token either: its secret address token is checked by the controller.
        $middleware->preventRequestForgery(except: ['stripe/webhook', 'shipstation/webhook/*']);

        // Signed-out mid-session (for example after a password change): back to that panel's sign-in.
        $middleware->redirectGuestsTo(fn (): string => Filament::getCurrentOrDefaultPanel()->getLoginUrl() ?? '/');
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
