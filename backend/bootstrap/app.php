<?php

use App\Exceptions\ApiErrorRenderer;
use App\Http\Middleware\EnsureRole;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Sanctum SPA auth: session + CSRF for requests from SANCTUM_STATEFUL_DOMAINS.
        $middleware->statefulApi();

        $middleware->alias(['role' => EnsureRole::class]);

        // Role check (403) runs right after authentication and before route-model binding,
        // so a wrong role never learns whether a request id exists (API contract §2).
        $middleware->appendToPriorityList(AuthenticatesRequests::class, EnsureRole::class);

        // Authenticated, role-shaped data must never be cached and replayed to another user.
        $middleware->api(append: ['cache.headers:no_store;private']);

        // API guests get a 401 JSON error, not a redirect.
        $middleware->redirectGuestsTo(fn (Request $request) => $request->is('api/*') ? null : '/');
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        $exceptions->render(fn (Throwable $e, Request $request) => (new ApiErrorRenderer)($e, $request));
    })->create();
