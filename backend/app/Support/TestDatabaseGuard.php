<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Fails closed before tests or destructive database commands touch anything but the test database.
 *
 * Passes only if the connection is MySQL, is configured for database `procurement_test` and
 * account `procurement_test`, the live session reports that same database and account, and that
 * account's grants reach no other database. The environment name (--env=testing, .env.testing)
 * is deliberately not trusted: it only chooses which settings load, not where they point.
 */
class TestDatabaseGuard
{
    public const DATABASE = 'procurement_test';

    public const USERNAME = 'procurement_test';

    /** @var array<string, true> connections already verified in this process */
    private static array $verified = [];

    public static function assertSafe(?string $connection = null): void
    {
        $name = $connection ?? config('database.default');
        $config = config("database.connections.$name");

        if (isset(self::$verified[$name]) && self::$verified[$name] === self::fingerprint($config)) {
            return;
        }

        $driver = $config['driver'] ?? null;
        $database = $config['database'] ?? null;
        $username = $config['username'] ?? null;

        if (! in_array($driver, ['mysql', 'mariadb'], true) || $database !== self::DATABASE || $username !== self::USERNAME || ! empty($config['url'])) {
            self::refuse($name, "configured driver=$driver database=$database username=$username".(empty($config['url']) ? '' : ' (DB_URL set)'));
        }

        $session = DB::connection($name)->selectOne('select database() as db, current_user() as account');
        $account = explode('@', (string) $session->account)[0];

        if ($session->db !== self::DATABASE || $account !== self::USERNAME) {
            self::refuse($name, "live database={$session->db} account={$session->account}");
        }

        foreach (DB::connection($name)->select('show grants') as $row) {
            $grant = (string) array_values((array) $row)[0];

            // `procurement\_test` is the exact (escaped) form; unescaped, `_` is a one-character
            // wildcard in grants. The official MySQL image writes the escaped form.
            $database = str_replace('_', '(\\\\)?_', self::DATABASE);
            $reachesOnlyTestDb = preg_match('/^GRANT .+ ON `'.$database.'`\.\* TO /', $grant) === 1;
            $isBareUsage = preg_match('/^GRANT USAGE ON \*\.\* TO /', $grant) === 1;

            if (! $reachesOnlyTestDb && ! $isBareUsage) {
                self::refuse($name, "account {$session->account} has a grant beyond ".self::DATABASE.": $grant");
            }
        }

        self::$verified[$name] = self::fingerprint($config);
    }

    /**
     * Whether db:wipe, migrate:fresh/refresh/reset/rollback may run, decided from configuration
     * at boot (no connection is opened). Every configured connection must point at the test
     * database as the test account, so `--database=` cannot name any other target either; the
     * account's grants (checked live by assertSafe in the tests) confine it to that database.
     *
     * @param  array<string, array<string, mixed>>  $connections
     */
    public static function allowsDestructiveCommands(array $connections, string $default): bool
    {
        if (! in_array($connections[$default]['driver'] ?? null, ['mysql', 'mariadb'], true)) {
            return false;
        }

        foreach ($connections as $config) {
            $database = $config['database'] ?? null;
            $username = $config['username'] ?? self::USERNAME; // sqlite has no account

            if ($database !== self::DATABASE || $username !== self::USERNAME || ! empty($config['url'])) {
                return false;
            }
        }

        return true;
    }

    private static function fingerprint(array $config): string
    {
        return implode('|', [$config['host'] ?? '', $config['port'] ?? '', $config['unix_socket'] ?? '', $config['database'] ?? '', $config['username'] ?? '']);
    }

    private static function refuse(string $connection, string $found): never
    {
        throw new RuntimeException(
            "Refusing to use database connection [$connection]: expected database ".self::DATABASE.' and account '
            .self::USERNAME." with no other grants; found $found. See backend/README.md (Testing)."
        );
    }
}
