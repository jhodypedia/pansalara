<?php

use App\Exceptions\ApiExceptionRenderer;
use App\Http\Middleware\AssignRequestId;
use App\Http\Middleware\EnsurePermission;
use App\Http\Middleware\EnsurePlatformPermission;
use App\Http\Middleware\EstablishTenantContext;
use App\Http\Middleware\ResolveAccountContext;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Laravel\Sanctum\Http\Middleware\CheckAbilities;
use Laravel\Sanctum\Http\Middleware\CheckForAnyAbility;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Request id assignment runs first so every later middleware, log line,
        // and error response can reference it.
        $middleware->prepend(AssignRequestId::class);

        // Sanctum guards bearer tokens for the API. The `web` guard is not used
        // by these routes: there are no cookies to fall back on, so a CSRF-less
        // stateful request cannot be authenticated.
        // Sanctum's ability middlewares are not aliased by the package, so a
        // route using `abilities:session` would fail with "Target class
        // [abilities] does not exist" — at request time, not at boot, which
        // makes it easy to miss. Registering them here is the supported way.
        $middleware->alias([
            'permission' => EnsurePermission::class,
            'platform.permission' => EnsurePlatformPermission::class,
            'tenant' => EstablishTenantContext::class,
            'account' => ResolveAccountContext::class,
            'abilities' => CheckAbilities::class,
            'ability' => CheckForAnyAbility::class,
        ]);

        // Sanctum's stateful domains are intentionally empty: this API is
        // token-authenticated, not cookie-authenticated.
        $middleware->statefulApi();
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        // Everything the API returns goes through one renderer, so the envelope
        // can never drift between controllers and framework exceptions.
        $exceptions->render(function (Throwable $e, Request $request) {
            return ApiExceptionRenderer::render($e, $request);
        });
    })->create();
