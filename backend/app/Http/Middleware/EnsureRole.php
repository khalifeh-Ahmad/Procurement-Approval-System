<?php

namespace App\Http\Middleware;

use App\Exceptions\ApiException;
use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Route-level role gate: "may this role ever use this endpoint?" -> 403.
 * It never looks at a specific request, so a 403 reveals nothing about what exists.
 * Usage: ->middleware('role:EMPLOYEE')
 */
class EnsureRole
{
    public function handle(Request $request, Closure $next, string ...$roles): Response
    {
        $user = $request->user() ?? throw new AuthenticationException;

        if (! in_array($user->role->value, $roles, true)) {
            throw ApiException::forbiddenRole();
        }

        return $next($request);
    }
}
