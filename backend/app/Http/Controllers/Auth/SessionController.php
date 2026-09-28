<?php

namespace App\Http\Controllers\Auth;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Http\Requests\LoginRequest;
use App\Http\Resources\UserResource;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

/** Sanctum SPA (cookie session) authentication. No API tokens are issued. */
class SessionController extends Controller
{
    public function store(LoginRequest $request): UserResource
    {
        // Sanctum only starts a session for requests from a configured stateful origin
        // (SANCTUM_STATEFUL_DOMAINS). Anything else cannot hold a cookie session.
        if (! $request->hasSession()) {
            throw new ApiException(403, 'STATEFUL_ORIGIN_REQUIRED', 'Log in from the configured frontend origin.');
        }

        if (! Auth::guard('web')->attempt($request->only('email', 'password'))) {
            throw ValidationException::withMessages(['email' => 'These credentials do not match our records.']);
        }

        // Prevent session fixation.
        $request->session()->regenerate();

        return new UserResource(Auth::guard('web')->user());
    }

    public function show(Request $request): UserResource
    {
        return new UserResource($request->user());
    }

    public function destroy(Request $request): Response
    {
        Auth::guard('web')->logout();

        if ($request->hasSession()) {
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        return response()->noContent();
    }
}
