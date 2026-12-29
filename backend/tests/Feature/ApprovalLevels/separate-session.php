<?php

/*
 * One API request in a PHP process (and so a MySQL session) of its own, for the SeparateSessions trait:
 *   php separate-session.php '{"user":1,"method":"POST","path":"/api/requests/1/approve","body":{...}}'
 * "method" is POST unless given. Prints LOCKING purchase_requests and LOCKING budgets, each just before the
 * first statement that locks a row there (creating a budget does so in its insert), then RESULT {json}.
 * With "pause_before", prints PAUSED before the first statement that starts so, and goes on once it gets the named
 * lock 'separate-session'.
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

$announced = [];
DB::connection()->beforeExecuting(function (string $sql) use (&$announced) {
    foreach (['purchase_requests', 'budgets'] as $table) {
        $locks = str_contains($sql, "from `$table`") && str_contains($sql, 'for update')
            || str_starts_with($sql, "update `$table`") || str_starts_with($sql, "insert into `$table`");
        if ($locks && ! in_array($table, $announced, true)) {
            $announced[] = $table;
            fwrite(STDOUT, "LOCKING $table\n");
        }
    }
});

$pauseBefore = $call['pause_before'] ?? null;
DB::connection()->beforeExecuting(function (string $sql) use (&$pauseBefore) {
    if ($pauseBefore !== null && str_starts_with($sql, $pauseBefore)) {
        $pauseBefore = null;
        fwrite(STDOUT, "PAUSED\n");
        DB::scalar("select get_lock('separate-session', 20)");
        DB::scalar("select release_lock('separate-session')");
    }
});

Auth::guard('web')->setUser(User::query()->findOrFail($call['user']));

$response = $app->make(HttpKernel::class)->handle(Request::create(
    $call['path'], $call['method'] ?? 'POST',
    server: ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'],
    content: json_encode($call['body'], JSON_THROW_ON_ERROR),
));

$body = json_decode($response->getContent(), true);
fwrite(STDOUT, 'RESULT '.json_encode([
    'status' => $response->getStatusCode(),
    'code' => $body['code'] ?? null,
    'details' => $body['details'] ?? null,
    'message' => $body['message'] ?? null,
    'errors' => $body['errors'] ?? null,
])."\n");
