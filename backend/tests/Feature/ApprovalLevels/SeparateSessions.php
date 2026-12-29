<?php

namespace Tests\Feature\ApprovalLevels;

use App\Models\PurchaseRequest;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

/**
 * Two parties at once: each request runs in a PHP process and MySQL session of its own
 * (separate-session.php), so the test using this must commit its data (DatabaseTruncation).
 */
trait SeparateSessions
{
    /** With $pauseBefore, the session stops before its first statement that starts so, until pausedTogether() lets it go on. */
    private function separateSession(User $as, string $path, array $body, string $method = 'POST', ?string $pauseBefore = null): Process
    {
        // Explicit, not only inherited: the child must load .env.testing and never .env.
        return new Process(
            [PHP_BINARY, __DIR__.'/separate-session.php', json_encode(['user' => $as->id, 'method' => $method, 'path' => $path, 'body' => $body, 'pause_before' => $pauseBefore])],
            base_path(),
            ['APP_ENV' => 'testing', 'DB_CONNECTION' => 'mysql', 'DB_DATABASE' => 'procurement_test', 'DB_USERNAME' => 'procurement_test', 'DB_URL' => ''],
            timeout: 30,
        );
    }

    private function process(User $as, PurchaseRequest $request, string $action, array $body): Process
    {
        return $this->separateSession($as, "/api/requests/{$request->id}/$action", $body);
    }

    /** @return array{status: int, code: ?string, details: ?array, message: ?string, errors: ?array} */
    private function resultOf(Process $process): array
    {
        $this->assertSame(1, preg_match('/^RESULT (.+)$/m', $process->getOutput(), $match), $process->getOutput().$process->getErrorOutput());

        return json_decode($match[1], true);
    }

    /** The other party's request, complete and committed; it must succeed (with $status). */
    private function otherSession(User $as, PurchaseRequest $request, string $action, array $body, int $status = 200): void
    {
        $process = $this->process($as, $request, $action, $body);
        $process->run();
        $this->assertSame($status, $this->resultOf($process)['status'], $process->getOutput());
    }

    /** Runs $other when this session is about to execute the first statement containing every given part. */
    private function justBefore(array $parts, callable $other): void
    {
        $done = false;
        DB::connection()->beforeExecuting(function (string $sql) use (&$done, $parts, $other) {
            if (! $done && array_filter($parts, fn (string $part) => ! str_contains($sql, $part)) === []) {
                $done = true;
                $other();
            }
        });
        $this->beforeApplicationDestroyed(function () use (&$done, $parts) {
            $this->assertTrue($done, 'Never executed: '.implode(' … ', $parts));
        });
    }

    /** Runs $other when this session is about to lock its row of $table, having already read the request. */
    private function justBeforeTheLock(callable $other, string $table = 'purchase_requests'): void
    {
        $this->justBefore(["`$table`", 'for update'], $other);
    }

    /** Starts the requests, releases the row only once all of them wait for it, and returns their results. */
    private function inParallel(Model $row, Process ...$sessions): array
    {
        return $this->whileHeld(
            fn ($holder) => $holder->select("select id from {$row->getTable()} where id = ? for update", [$row->getKey()]),
            $row->getTable(), $sessions,
        );
    }

    /**
     * A third session runs $hold in a transaction. Once every session waits for it in $table, $meanwhile
     * runs; then the third session rolls back and the sessions finish.
     */
    private function whileHeld(callable $hold, string $table, array $sessions, ?callable $meanwhile = null): array
    {
        config(['database.connections.lock_holder' => config('database.connections.'.config('database.default'))]);
        $holder = DB::connection('lock_holder');
        $holder->beginTransaction();

        try {
            $hold($holder);
            $this->startAndAwaitLock($table, $sessions);
            if ($meanwhile !== null) {
                $meanwhile();
            }
        } finally {
            $holder->rollBack();
            DB::purge('lock_holder');
            foreach ($sessions as $session) {
                if ($session->isStarted()) {
                    $session->wait();
                }
            }
        }

        return array_map($this->resultOf(...), $sessions);
    }

    /** Starts sessions made with $pauseBefore, lets them go on only once all of them have stopped there, and returns their results. */
    private function pausedTogether(Process ...$sessions): array
    {
        config(['database.connections.lock_holder' => config('database.connections.'.config('database.default'))]);
        $this->assertSame(1, DB::connection('lock_holder')->scalar("select get_lock('separate-session', 0)"));

        try {
            array_map(fn (Process $session) => $session->start(), $sessions);
            $deadline = microtime(true) + 20;
            do {
                usleep(20_000);
                $output = array_map(fn (Process $session) => $session->getOutput().$session->getErrorOutput(), $sessions);
                $this->assertLessThan($deadline, microtime(true), 'Every session stops: '.implode($output));
                $this->assertStringNotContainsString('RESULT', implode($output), 'No session finishes without stopping');
            } while (array_filter($output, fn (string $text) => ! str_contains($text, "PAUSED\n")) !== []);
        } finally {
            DB::purge('lock_holder'); // releases the named lock
            foreach ($sessions as $session) {
                if ($session->isStarted()) {
                    $session->wait();
                }
            }
        }

        return array_map($this->resultOf(...), $sessions);
    }

    /**
     * Returns once every session waits for a row lock in $table. Each announces which lock it is about to
     * ask for; that they really wait is MySQL's own count (the test account may not read
     * performance_schema.data_lock_waits, but any account may read this status variable).
     */
    private function startAndAwaitLock(string $table, array $sessions): void
    {
        $waiting = fn () => (int) DB::selectOne("show global status like 'Innodb_row_lock_current_waits'")->Value;
        $before = $waiting();

        foreach ($sessions as $session) {
            $session->start();
        }

        $deadline = microtime(true) + 20;
        do {
            usleep(20_000);
            $output = implode('', array_map(fn (Process $session) => $session->getOutput().$session->getErrorOutput(), $sessions));
            $this->assertLessThan($deadline, microtime(true), "Every session waits for its lock in $table: $output");
            $this->assertStringNotContainsString('RESULT', $output, "No session finishes without waiting in $table");
            $announced = array_filter($sessions, fn (Process $session) => str_ends_with($session->getOutput(), "LOCKING $table\n"));
        } while (count($announced) < count($sessions) || $waiting() < $before + count($sessions));
    }
}
