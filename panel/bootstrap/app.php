<?php

use App\Api\ApiError;
use App\Http\Middleware\AuthenticateApiToken;
use App\Http\Middleware\EnsureAccountNotLocked;
use App\Http\Middleware\EnsurePasswordChanged;
use App\Http\Middleware\EnsureRole;
use App\Http\Middleware\EnsureTwoFactorForAdmins;
use App\Http\Middleware\GuardSuspendedSites;
use App\Http\Middleware\RequireApiAbility;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\SetLocale;
use App\Oidc\OidcSettings;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\HandleCors;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        // The own API (E-261): stateless, versioned in the path.
        api: __DIR__.'/../routes/api.php',
        apiPrefix: 'api/v1',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Administration and customer area (E-143).
        $middleware->alias([
            'role' => EnsureRole::class,
            'api.token' => AuthenticateApiToken::class,
            'api.ability' => RequireApiAbility::class,
        ]);
        // "Verwalten" on the homepage links with ?login=pocket-id (E-130,
        // E-263): a guest goes straight to Pocket ID and comes back to the
        // page. The address of the page is kept as the intended one.
        $middleware->redirectGuestsTo(fn (Request $request) => $request->query('login') === 'pocket-id' && OidcSettings::configured()
            ? route('oidc.redirect')
            : route('login'));
        // No CORS (E-261): the API is called from servers, never from a
        // browser, and the panel itself needs no cross-origin requests.
        $middleware->remove(HandleCors::class);
        // On every answer, also error pages outside the routes (E-157).
        $middleware->append(SecurityHeaders::class);
        $middleware->web(append: [
            SetLocale::class,
            EnsureAccountNotLocked::class,
            EnsurePasswordChanged::class,
            EnsureTwoFactorForAdmins::class,
            // After the route parameters are bound (E-127).
            GuardSuspendedSites::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Errors of the API in its own form (E-261), never an HTML page.
        $exceptions->render(fn (Throwable $e, Request $request) => $request->is('api/*') ? ApiError::fromException($e, $request) : null);
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
