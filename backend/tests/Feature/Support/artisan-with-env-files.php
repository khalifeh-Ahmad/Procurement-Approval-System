<?php

/*
 * artisan, reading its .env files from another folder, for E2eServeGuardTest:
 *   php artisan-with-env-files.php <folder> e2e:serve --env=testing
 */

use Symfony\Component\Console\Input\ArgvInput;

require __DIR__.'/../../../vendor/autoload.php';

$app = require __DIR__.'/../../../bootstrap/app.php';
$app->useEnvironmentPath($_SERVER['argv'][1]);
array_splice($_SERVER['argv'], 1, 1); // Laravel also looks for --env in here

exit($app->handleCommand(new ArgvInput));
