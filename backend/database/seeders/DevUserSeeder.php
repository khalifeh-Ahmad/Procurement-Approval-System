<?php

namespace Database\Seeders;

use App\Enums\Role;
use App\Models\Department;
use App\Models\User;
use Illuminate\Database\Seeder;
use RuntimeException;

/**
 * Development-only accounts: one per role, and a second Manager. Fictional names, reserved .test domain,
 * and a shared throwaway password. The Employee works in Operations; nobody else needs a department. Refuses to run outside local/testing.
 */
class DevUserSeeder extends Seeder
{
    public const PASSWORD = 'password';

    public function run(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new RuntimeException('DevUserSeeder only runs in the local or testing environment.');
        }

        $this->call(DepartmentSeeder::class);
        $operations = Department::query()->where('name', 'Operations')->firstOrFail();

        $users = [
            ['name' => 'Dev Employee', 'email' => 'employee@procurement.test', 'role' => Role::Employee, 'department_id' => $operations->id],
            ['name' => 'Dev Procurement', 'email' => 'procurement@procurement.test', 'role' => Role::Procurement],
            ['name' => 'Dev Manager', 'email' => 'manager@procurement.test', 'role' => Role::Manager],
            // A second Manager, so that assignment and "not your request" can be tried locally.
            ['name' => 'Dev Manager Two', 'email' => 'manager2@procurement.test', 'role' => Role::Manager],
            ['name' => 'Dev Finance', 'email' => 'finance@procurement.test', 'role' => Role::Finance],
        ];

        foreach ($users as $user) {
            User::query()->updateOrCreate(
                ['email' => $user['email']],
                [...$user, 'password' => self::PASSWORD],
            );
        }
    }
}
