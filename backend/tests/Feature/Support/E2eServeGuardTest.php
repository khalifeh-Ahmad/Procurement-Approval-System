<?php

namespace Tests\Feature\Support;

use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * `artisan e2e:serve`, what `npm run test:e2e` starts its API with (frontend/playwright.config.ts):
 * with a missing or wrong .env.testing it must stop before it opens a connection, let alone writes.
 *
 * It runs as a real artisan process on .env files made up here. They name the development database,
 * but on a port where only this test listens: nothing here can reach a real database, and any
 * attempt to connect is noticed.
 */
class E2eServeGuardTest extends TestCase
{
    private const DEVELOPMENT = ['APP_ENV' => 'local', 'DB_DATABASE' => 'procurement', 'DB_USERNAME' => 'procurement'];

    private const TESTING = ['APP_ENV' => 'testing', 'DB_DATABASE' => 'procurement_test', 'DB_USERNAME' => 'procurement_test'];

    private string $folder;

    /** @var resource a port that never answers, in place of MySQL */
    private $decoy;

    protected function setUp(): void
    {
        parent::setUp();

        $this->folder = sys_get_temp_dir().'/env-files-'.bin2hex(random_bytes(6));
        File::makeDirectory($this->folder);
        $this->decoy = stream_socket_server('tcp://127.0.0.1:0');
        $this->envFile('.env', self::DEVELOPMENT);
    }

    protected function tearDown(): void
    {
        fclose($this->decoy);
        File::deleteDirectory($this->folder);

        parent::tearDown();
    }

    private function envFile(string $name, array $settings): void
    {
        $port = explode(':', stream_socket_get_name($this->decoy, false))[1];
        $settings += ['DB_CONNECTION' => 'mysql', 'DB_HOST' => '127.0.0.1', 'DB_PORT' => $port, 'DB_PASSWORD' => 'made-up', 'LOG_CHANNEL' => 'null'];

        File::put("$this->folder/$name", implode("\n", array_map(fn ($key, $value) => "$key=$value", array_keys($settings), $settings)));
    }

    private function assertRefuses(string $found): void
    {
        // Without the settings phpunit.xml and CI export, which would win over the files.
        $unset = array_fill_keys(['DB_CONNECTION', 'DB_HOST', 'DB_PORT', 'DB_DATABASE', 'DB_USERNAME', 'DB_PASSWORD', 'DB_URL', 'DB_SOCKET'], false);

        $process = new Process(
            [PHP_BINARY, __DIR__.'/artisan-with-env-files.php', $this->folder, 'e2e:serve', '--env=testing', '--port=0', '--no-ansi'],
            base_path(), ['APP_ENV' => 'testing', ...$unset], timeout: 15,
        );
        $process->run();
        $output = $process->getOutput().$process->getErrorOutput();

        $this->assertSame(1, $process->getExitCode(), $output);
        $this->assertStringContainsString('Refusing to use database connection', $process->getErrorOutput(), 'Playwright shows only stderr');
        $this->assertStringContainsString($found, $process->getErrorOutput());
        $this->assertStringNotContainsString('made-up', $output, 'Never echo the password');
        $this->assertFalse(@stream_socket_accept($this->decoy, 0), 'Refused before connecting');
    }

    public function test_without_env_testing_the_development_settings_are_refused(): void
    {
        $this->assertRefuses('database=procurement username=procurement.');
    }

    public function test_a_wrong_env_testing_is_refused(): void
    {
        foreach ([
            'database=procurement username=procurement_test' => ['DB_DATABASE' => 'procurement'],
            'database=procurement_test username=procurement.' => ['DB_USERNAME' => 'procurement'],
            '(DB_URL set)' => ['DB_URL' => 'mysql://procurement@127.0.0.1:1/procurement'],
            'database=procurement username=procurement.' => self::DEVELOPMENT, // an unchanged copy of .env
        ] as $found => $wrong) {
            $this->envFile('.env.testing', [...self::TESTING, ...$wrong]);
            $this->assertRefuses($found);
        }
    }
}
