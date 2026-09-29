<?php

namespace App\Providers;

use App\Support\TestDatabaseGuard;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        // Outside production, fail loudly on lazy loading and unknown attributes, so a resource
        // can never silently pull in a relation its query did not deliberately load.
        Model::shouldBeStrict(! $this->app->isProduction());

        RateLimiter::for('login', fn (Request $request) => Limit::perMinute(5)
            ->by(Str::lower((string) $request->input('email')).'|'.$request->ip()));

        // db:wipe and migrate:fresh/refresh/reset/rollback run only when every connection points
        // at the isolated test database and account; anywhere else (development, production) they
        // refuse. The check lives in each command's handle(), so it holds in every environment.
        // The development database can never be reset through Artisan (see README, Testing).
        DB::prohibitDestructiveCommands(! TestDatabaseGuard::allowsDestructiveCommands(
            config('database.connections'),
            config('database.default'),
        ));
    }
}
