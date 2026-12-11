<?php

use App\Http\Middleware\SecurityHeaders;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Stripe's webhook has no CSRF token: its signature over the raw body is checked by the controller.
        // ShipStation's webhook has no CSRF token either: its secret address token is checked by the controller.
        // The browser's content-policy reports carry no token either: the endpoint is rate- and size-limited.
        $middleware->preventRequestForgery(except: ['stripe/webhook', 'shipstation/webhook/*', 'csp-report']);

        // Only the APP_URL host is served (Laravel skips this in local and testing). A forged Host header
        // gets a 400, so no reset or invitation link can be built on another domain.
        $middleware->trustHosts(subdomains: false);

        $middleware->append(SecurityHeaders::class);

        // Signed-out mid-session (for example after a password change): back to that panel's sign-in.
        $middleware->redirectGuestsTo(fn (): string => Filament::getCurrentOrDefaultPanel()->getLoginUrl() ?? '/');
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Refused requests (403 and failed policy checks) are logged, which Laravel does not do by itself
        // (ASVS 7.2.1). Only the route name, never the address: invitation and reset links hold tokens.
        $exceptions->render(function (AuthorizationException|HttpExceptionInterface $exception, Request $request): null {
            if ($exception instanceof AuthorizationException || $exception->getStatusCode() === 403) {
                Log::warning('Access refused', [
                    'route' => $request->route()?->getName() ?? 'unnamed',
                    'method' => $request->method(),
                    'ip' => $request->ip(),
                    'staff_id' => Auth::guard('staff')->id(),
                    'user_id' => Auth::guard('web')->id(),
                ]);
            }

            return null;
        });

        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
