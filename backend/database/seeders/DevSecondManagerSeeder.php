<?php

namespace Database\Seeders;

use App\Enums\Role;
use App\Models\User;
use Illuminate\Database\Seeder;
use RuntimeException;

/**
 * Adds only the second dev Manager to an existing local database, without touching any other user:
 *   php artisan db:seed --class=DevSecondManagerSeeder
 * Idempotent: an existing manager2@procurement.test is left exactly as it is. Fresh databases get
 * the same account from DevUserSeeder. Refuses to run outside local/testing.
 */
class DevSecondManagerSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new RuntimeException('DevSecondManagerSeeder only runs in the local or testing environment.');
        }

        User::query()->firstOrCreate(
            ['email' => 'manager2@procurement.test'],
            ['name' => 'Dev Manager Two', 'role' => Role::Manager, 'password' => DevUserSeeder::PASSWORD],
        );
    }
}
