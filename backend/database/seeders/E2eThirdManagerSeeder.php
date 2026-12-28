<?php

namespace Database\Seeders;

use App\Enums\Role;
use App\Models\User;
use App\Support\TestDatabaseGuard;
use Illuminate\Database\Seeder;
use RuntimeException;

/**
 * "Dev Manager Three", for the browser journeys only: someone to reassign a two-level request to when
 * both dev Managers already have a level. Run by `artisan e2e:serve` (routes/console.php), never by
 * DatabaseSeeder. Refuses any environment but testing and any database but the isolated test one.
 * Idempotent.
 */
class E2eThirdManagerSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment('testing')) {
            throw new RuntimeException('E2eThirdManagerSeeder only runs in the testing environment.');
        }

        TestDatabaseGuard::assertSafe();

        User::query()->updateOrCreate(
            ['email' => 'manager3@procurement.test'],
            ['name' => 'Dev Manager Three', 'role' => Role::Manager, 'password' => DevUserSeeder::PASSWORD],
        );
    }
}
