<?php

namespace Tests\Feature\Support;

use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * What the API started by `artisan e2e:serve` is really connected to while it runs, asked over HTTP
 * (DATABASE() and CURRENT_USER() in the served process), when a development config cache turns up.
 *
 * It runs in a throwaway application folder: this project's code, but its own .env files and
 * bootstrap/cache, so the real ones are never touched. Its development settings name `procurement` on a
 * port where only this test listens: they cannot reach the real one, and any attempt is noticed.
 */
class E2eServedDatabaseTest extends TestCase
{
    use DatabaseTruncation;

    private const DB_SETTINGS = ['DB_CONNECTION', 'DB_HOST', 'DB_PORT', 'DB_DATABASE', 'DB_USERNAME', 'DB_PASSWORD', 'DB_URL', 'DB_SOCKET'];

    private string $folder;

    /** @var resource a port that never answers, in place of the development MySQL */
    private $decoy;

    private ?Process $server = null;

    private int $port;

    protected function setUp(): void
    {
        parent::setUp();

        $this->folder = sys_get_temp_dir().'/served-app-'.bin2hex(random_bytes(6));
        File::makeDirectory("$this->folder/bootstrap/cache", 0700, true);
        File::makeDirectory("$this->folder/public");
        foreach (['artisan', 'bootstrap/app.php', 'bootstrap/providers.php', 'public/index.php'] as $file) {
            File::copy(base_path($file), "$this->folder/$file"); // they find the application by their own path
        }
        foreach (['app', 'composer.json', 'config', 'database', 'resources', 'routes', 'storage', 'vendor'] as $shared) {
            symlink(base_path($shared), "$this->folder/$shared");
        }

        $this->decoy = stream_socket_server('tcp://127.0.0.1:0');
        $this->port = $this->portOf($free = stream_socket_server('tcp://127.0.0.1:0'));
        fclose($free);

        $this->developmentSettings('local');
        $test = config('database.connections.mysql');
        $this->envFile('.env.testing', [
            'APP_ENV' => 'testing', 'DB_CONNECTION' => 'mysql', 'DB_HOST' => $test['host'], 'DB_PORT' => $test['port'],
            'DB_SOCKET' => $test['unix_socket'], 'DB_DATABASE' => 'procurement_test', 'DB_USERNAME' => 'procurement_test',
        ]);
    }

    protected function tearDown(): void
    {
        if ($this->server?->isRunning()) {
            // `serve` handles no signals in the testing environment: stop its child, the server, first.
            (new Process(['pkill', '-P', (string) $this->server->getPid()]))->run();
            $this->server->stop(5);
        }
        fclose($this->decoy);
        array_map(unlink(...), array_filter(glob("$this->folder/*"), is_link(...))); // the links, not what they lead to
        File::deleteDirectory($this->folder);
        $this->truncateTablesForAllConnections(); // the accounts e2e:serve seeded

        parent::tearDown();
    }

    /** @param  resource  $socket */
    private function portOf($socket): int
    {
        return (int) explode(':', stream_socket_get_name($socket, false))[1];
    }

    private function envFile(string $name, array $settings): void
    {
        $settings += ['APP_KEY' => 'base64:'.base64_encode(str_repeat('k', 32)), 'LOG_CHANNEL' => 'null'];

        File::put("$this->folder/$name", implode("\n", array_map(fn ($key, $value) => "$key=$value", array_keys($settings), $settings)));
    }

    private function developmentSettings(string $environment): void
    {
        $this->envFile('.env', [
            'APP_ENV' => $environment, 'DB_CONNECTION' => 'mysql', 'DB_HOST' => '127.0.0.1', 'DB_PORT' => $this->portOf($this->decoy),
            'DB_DATABASE' => 'procurement', 'DB_USERNAME' => 'procurement', 'DB_PASSWORD' => 'made-up',
        ]);
    }

    /** artisan in the throwaway folder, without the settings phpunit.xml and CI export: they would win over the files. */
    private function command(array $arguments, array $environment = []): Process
    {
        return new Process(
            [PHP_BINARY, "$this->folder/artisan", ...$arguments, '--no-ansi'], $this->folder,
            [...array_fill_keys(['APP_ENV', 'APP_CONFIG_CACHE', 'APP_ROUTES_CACHE', ...self::DB_SETTINGS], false), ...$environment], timeout: 30,
        );
    }

    /** Only the password is not in a file: it is exported to the command, as in CI. */
    private function exportedPassword(): array
    {
        return ['DB_PASSWORD' => (string) config('database.connections.mysql.password')];
    }

    private function serve(): void
    {
        $this->server = $this->command(['e2e:serve', '--env=testing', "--port=$this->port"], $this->exportedPassword());
        $this->server->start();

        for ($attempt = 0; $attempt < 300 && $this->server->isRunning(); $attempt++) {
            if ($connection = @fsockopen('localhost', $this->port)) {
                fclose($connection);

                return;
            }
            Sleep::for(100)->milliseconds();
        }
        $this->fail('Not serving: '.$this->server->getOutput().$this->server->getErrorOutput());
    }

    private function assertServesTheTestDatabase(string $when): void
    {
        $response = Http::acceptJson()->timeout(10)->get("http://localhost:$this->port/api/testing/database");

        $this->assertSame(200, $response->status(), "$when: {$response->body()}");
        $this->assertSame('procurement_test', $response->json('database'), $when);
        $this->assertStringStartsWith('procurement_test@', $response->json('account'), $when);
        $this->assertFalse(@stream_socket_accept($this->decoy, 0), "$when: connected to the development settings");
    }

    public function test_a_development_config_cache_written_or_changed_during_the_run_is_ignored(): void
    {
        $this->serve();
        $this->assertServesTheTestDatabase('at the start');

        // The second one also claims to be the testing environment.
        foreach (['local', 'testing'] as $environment) {
            $this->developmentSettings($environment);
            $this->command(['config:cache'])->mustRun();
            $this->command(['route:cache'])->mustRun(); // `optimize` writes both

            // The cache is real: any other process in this folder now has the development settings.
            $seen = $this->command(['config:show', 'database.connections.mysql.username'])->mustRun()->getOutput();
            $this->assertMatchesRegularExpression('/ procurement\s*$/', $seen);

            $this->assertServesTheTestDatabase("with a config cache of $environment");
        }
    }

    public function test_a_development_config_cache_from_before_the_start_is_refused(): void
    {
        $this->command(['config:cache'])->mustRun();

        // .env.testing is correct, but Laravel reads no .env file at all when there is a config cache.
        $process = $this->command(['e2e:serve', '--env=testing', "--port=$this->port"], $this->exportedPassword());

        $this->assertSame(1, $process->run());
        $this->assertStringContainsString('found configured driver=mysql database=procurement username=procurement.', $process->getErrorOutput());
        $this->assertFalse(@stream_socket_accept($this->decoy, 0), 'Refused before connecting');
    }

    public function test_a_server_started_from_a_cached_test_config_keeps_the_connection_that_was_checked(): void
    {
        $this->command(['config:cache', '--env=testing'], $this->exportedPassword())->mustRun();
        $this->serve();

        // Neither the cache nor .env.testing is left to say where the test database is; only .env is.
        File::delete(["$this->folder/bootstrap/cache/config.php", "$this->folder/.env.testing"]);

        $this->assertServesTheTestDatabase('without the files it started from');
    }

    public function test_the_route_that_names_the_database_exists_only_in_testing(): void
    {
        $routes = fn (string $environment) => $this->command(['route:list', '--path=testing', "--env=$environment"])->mustRun()->getOutput();

        $this->assertStringContainsString('api/testing/database', $routes('testing'));
        foreach (['local', 'production'] as $environment) {
            $this->assertStringNotContainsString('api/testing/database', $routes($environment), $environment);
        }
    }
}
