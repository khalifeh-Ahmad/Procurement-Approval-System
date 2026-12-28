<?php

namespace Tests\Feature\Seeders;

use App\Enums\Role;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\E2eThirdManagerSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

class E2eThirdManagerSeederTest extends TestCase
{
    use RefreshDatabase;

    private const EMAIL = 'manager3@procurement.test';

    private function assertRefuses(string $message): void
    {
        try {
            $this->app->call([new E2eThirdManagerSeeder, 'run']);
            $this->fail('The seeder ran.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString($message, $e->getMessage());
        }
    }

    public function test_it_adds_one_manager_however_often_it_runs(): void
    {
        $this->seed(E2eThirdManagerSeeder::class);
        $this->seed(E2eThirdManagerSeeder::class);

        $user = User::query()->where('email', self::EMAIL)->sole();
        $this->assertSame(['Dev Manager Three', Role::Manager], [$user->name, $user->role]);
    }

    public function test_the_default_seeder_does_not_add_it(): void
    {
        $this->seed(DatabaseSeeder::class);

        $this->assertDatabaseMissing('users', ['email' => self::EMAIL]);
    }

    public function test_it_refuses_every_environment_but_testing(): void
    {
        foreach (['local', 'production', 'staging'] as $environment) {
            $this->app['env'] = $environment;
            $this->assertRefuses('only runs in the testing environment');
        }

        $this->assertDatabaseMissing('users', ['email' => self::EMAIL]);
    }

    public function test_it_refuses_another_database_even_in_testing(): void
    {
        $default = config('database.default');
        config(['database.connections.dev_like' => [...config("database.connections.$default"), 'database' => 'procurement', 'username' => 'procurement']]);

        try {
            config(['database.default' => 'dev_like']);
            $this->assertRefuses('Refusing to use database connection [dev_like]');
            $this->assertArrayNotHasKey('dev_like', DB::getConnections(), 'Refused before connecting');
        } finally {
            config(['database.default' => $default]); // RefreshDatabase rolls back on the default connection
        }

        $this->assertDatabaseMissing('users', ['email' => self::EMAIL]);
    }
}
