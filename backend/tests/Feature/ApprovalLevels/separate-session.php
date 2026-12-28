<?php

/*
 * One API request in a PHP process (and so a MySQL session) of its own, for TwoLevelLockTest:
 *   php separate-session.php '{"user":1,"path":"/api/requests/1/approve","body":{...}}'
 * Prints LOCKING just before it asks for the purchase_requests row lock, then RESULT {json}.
 * Refuses to run on anything but the isolated test database.
 */

use App\Models\User;
use App\Support\TestDatabaseGuard;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

if (getenv('APP_ENV') !== 'testing') {
    throw new RuntimeException('separate-session.php runs only for the test suite.');
}

require __DIR__.'/../../../vendor/autoload.php';

$app = require __DIR__.'/../../../bootstrap/app.php';
$app->make(ConsoleKernel::class)->bootstrap();
TestDatabaseGuard::assertSafe();

$call = json_decode($argv[1], true, flags: JSON_THROW_ON_ERROR);

$announced = false;
DB::connection()->beforeExecuting(function (string $sql) use (&$announced) {
    if (! $announced && str_contains($sql, 'purchase_requests') && str_contains($sql, 'for update')) {
        $announced = true;
        fwrite(STDOUT, "LOCKING\n");
    }
});

Auth::guard('web')->setUser(User::query()->findOrFail($call['user']));

$response = $app->make(HttpKernel::class)->handle(Request::create(
    $call['path'], 'POST',
    server: ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'],
    content: json_encode($call['body'], JSON_THROW_ON_ERROR),
));

$body = json_decode($response->getContent(), true);
fwrite(STDOUT, 'RESULT '.json_encode([
    'status' => $response->getStatusCode(),
    'code' => $body['code'] ?? null,
    'details' => $body['details'] ?? null,
])."\n");
