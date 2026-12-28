<?php

namespace Database\Seeders;

use App\Models\Department;
use Illuminate\Database\Seeder;
use RuntimeException;

/**
 * Sample departments for development. Idempotent, and leaves any other department (such as the
 * migration's "General") as it is. Refuses to run outside local/testing.
 */
class DepartmentSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new RuntimeException('DepartmentSeeder only runs in the local or testing environment.');
        }

        foreach (['Operations', 'Marketing', 'IT'] as $name) {
            Department::query()->firstOrCreate(['name' => $name]);
        }
    }
}
