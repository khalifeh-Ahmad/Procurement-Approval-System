<?php

namespace Tests\Feature\Support;

use App\Support\TestDatabaseGuard;
use Illuminate\Support\Facades\DB;
use Mockery;
use RuntimeException;
use Tests\TestCase;

/**
 * The guard's refusals. Every refused connection here is rejected on its configuration, before any
 * connection is opened, so no test ever connects to (let alone changes) another database.
 */
class TestDatabaseGuardTest extends TestCase
{
    private function connectionLike(string $name, array $overrides): void
    {
        config(["database.connections.$name" => array_merge(config('database.connections.mysql'), $overrides)]);
    }

    private function assertRefused(string $connection): void
    {
        try {
            TestDatabaseGuard::assertSafe($connection);
            $this->fail("Connection [$connection] was accepted.");
        } catch (RuntimeException $e) {
            $this->assertStringContainsString("Refusing to use database connection [$connection]", $e->getMessage());
            $password = (string) config("database.connections.$connection.password");
            if ($password !== '') {
                $this->assertStringNotContainsString($password, $e->getMessage(), 'Never echo the password');
            }
        }

        $this->assertArrayNotHasKey($connection, DB::getConnections(), 'Refused before connecting');
    }

    public function test_the_suite_runs_on_the_test_database_as_the_test_account(): void
    {
        $session = DB::selectOne('select database() as db, current_user() as account');

        $this->assertSame('procurement_test', $session->db);
        $this->assertStringStartsWith('procurement_test@', $session->account);
        TestDatabaseGuard::assertSafe();
    }

    public function test_the_development_database_or_account_is_refused(): void
    {
        $this->connectionLike('dev_database', ['database' => 'procurement']);
        $this->connectionLike('dev_account', ['username' => 'procurement']);
        $this->connectionLike('dev_both', ['database' => 'procurement', 'username' => 'procurement']);
        $this->connectionLike('by_url', ['url' => 'mysql://procurement@127.0.0.1/procurement']);
        $this->connectionLike('not_mysql', ['driver' => 'sqlite', 'database' => 'procurement_test']);

        foreach (['dev_database', 'dev_account', 'dev_both', 'by_url', 'not_mysql'] as $connection) {
            $this->assertRefused($connection);
        }
    }

    public function test_a_live_session_that_is_not_the_configured_one_is_refused(): void
    {
        $test = ['db' => 'procurement_test', 'account' => 'procurement_test@localhost'];
        $grant = 'GRANT ALL PRIVILEGES ON `procurement\\_test`.* TO `procurement_test`@`localhost`';

        foreach ([
            'database' => [[...$test, 'db' => 'procurement'], $grant, 'live database=procurement '],
            'account' => [[...$test, 'account' => 'procurement@localhost'], $grant, 'account=procurement@localhost'],
            'grants' => [$test, 'GRANT ALL PRIVILEGES ON `procurement`.* TO `procurement_test`@`localhost`', 'has a grant beyond procurement_test'],
        ] as $case => [$session, $grants, $message]) {
            $this->connectionLike("live_$case", []); // configured as the test database; only the session differs
            $connection = Mockery::mock();
            $connection->shouldReceive('selectOne')->andReturn((object) $session);
            $connection->shouldReceive('select')->with('show grants')->andReturn([(object) ['Grants' => $grants]]);
            DB::shouldReceive('connection')->with("live_$case")->andReturn($connection);

            try {
                TestDatabaseGuard::assertSafe("live_$case");
                $this->fail("Accepted: $case");
            } catch (RuntimeException $e) {
                $this->assertStringContainsString($message, $e->getMessage());
            }
        }
    }

    public function test_destructive_commands_are_allowed_only_when_every_connection_is_the_test_one(): void
    {
        $connections = config('database.connections');
        $this->assertTrue(TestDatabaseGuard::allowsDestructiveCommands($connections, 'mysql'), 'The test configuration');

        $unsafe = [
            'default is the dev database' => ['mysql', ['database' => 'procurement']],
            'default is the dev account' => ['mysql', ['username' => 'procurement']],
            'default uses DB_URL' => ['mysql', ['url' => 'mysql://procurement@127.0.0.1/procurement']],
            // --database=mariadb must not be a way around the check.
            'another connection is the dev database' => ['mariadb', ['database' => 'procurement']],
            'another connection is the dev account' => ['pgsql', ['username' => 'procurement']],
        ];

        foreach ($unsafe as $case => [$connection, $overrides]) {
            $changed = $connections;
            $changed[$connection] = array_merge($changed[$connection], $overrides);

            $this->assertFalse(TestDatabaseGuard::allowsDestructiveCommands($changed, 'mysql'), $case);
        }

        $this->assertFalse(TestDatabaseGuard::allowsDestructiveCommands($connections, 'sqlite'), 'default is not MySQL');
    }

    public function test_the_test_configuration_leaves_migrate_fresh_usable_for_the_suite(): void
    {
        // Prohibited commands return FAILURE without touching the database; --pretend runs nothing.
        $this->artisan('migrate:rollback', ['--pretend' => true, '--step' => 1])->assertSuccessful();
    }
}
