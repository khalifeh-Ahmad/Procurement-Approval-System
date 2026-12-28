<?php

use App\Support\TestDatabaseGuard;
use Database\Seeders\E2eBudgetSeeder;
use Database\Seeders\E2eThirdManagerSeeder;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// The API for the browser tests (frontend/playwright.config.ts). --env=testing alone does not say which
// database it is: without a .env.testing, Laravel falls back to .env, the development settings. So the
// live connection is checked first, and the steps after it use that same connection, in this process.
Artisan::command('e2e:serve {--port=8101}', function () {
    try {
        TestDatabaseGuard::assertSafe();
    } catch (RuntimeException $e) {
        fwrite(STDERR, $e->getMessage()."\n"); // Playwright shows only stderr

        return 1;
    }

    // Non-destructive: pending migrations, the dev accounts, and a third Manager and budgets that exist only here.
    foreach ([
        ['migrate', ['--force' => true]],
        ['db:seed', ['--force' => true]],
        ['db:seed', ['--class' => E2eThirdManagerSeeder::class, '--force' => true]],
        ['db:seed', ['--class' => E2eBudgetSeeder::class, '--force' => true]],
    ] as [$command, $options]) {
        if ($this->call($command, $options) !== 0) {
            return 1;
        }
    }

    // The server process boots Laravel again on every request, so the connection checked above is fixed in
    // its environment (--no-reload passes $_ENV on), which wins over every .env file. A cached config would
    // win over that, whoever writes one during the run: look for it where no file can ever exist. The same for
    // cached routes: development ones lack /api/testing/database, which the browser tests ask.
    $checked = config('database.connections.'.config('database.default'));
    foreach ([
        'APP_ENV' => 'testing',
        'APP_CONFIG_CACHE' => '/dev/null/config.php',
        'APP_ROUTES_CACHE' => '/dev/null/routes.php',
        'DB_CONNECTION' => config('database.default'),
        'DB_URL' => '',
        'DB_HOST' => $checked['host'],
        'DB_PORT' => $checked['port'],
        'DB_SOCKET' => $checked['unix_socket'],
        'DB_DATABASE' => $checked['database'],
        'DB_USERNAME' => $checked['username'],
        'DB_PASSWORD' => $checked['password'],
    ] as $name => $value) {
        $_ENV[$name] = (string) $value;
    }

    return $this->call('serve', ['--host' => 'localhost', '--port' => $this->option('port'), '--no-reload' => true]);
})->purpose('Migrate, seed and serve the isolated test database for the browser tests');
