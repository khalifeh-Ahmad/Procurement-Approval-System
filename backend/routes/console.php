<?php

use App\Support\TestDatabaseGuard;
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

    // Non-destructive: pending migrations, the dev accounts, and a third Manager that exists only here.
    foreach ([
        ['migrate', ['--force' => true]],
        ['db:seed', ['--force' => true]],
        ['db:seed', ['--class' => E2eThirdManagerSeeder::class, '--force' => true]],
    ] as [$command, $options]) {
        if ($this->call($command, $options) !== 0) {
            return 1;
        }
    }

    // --no-reload hands the settings checked above (they are in $_ENV) to the server process. That process
    // gets no --env, and still reads a file for what is missing: name the environment, and leave no
    // DB_URL to be found in .env, since it would replace the database and account.
    $_ENV['APP_ENV'] = 'testing';
    $_ENV['DB_URL'] = '';

    return $this->call('serve', ['--host' => 'localhost', '--port' => $this->option('port'), '--no-reload' => true]);
})->purpose('Migrate, seed and serve the isolated test database for the browser tests');
