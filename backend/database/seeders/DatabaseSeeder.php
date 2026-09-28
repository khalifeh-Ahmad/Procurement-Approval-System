<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        // No production seed data exists. Dev accounts only in local/testing.
        if (app()->environment(['local', 'testing'])) {
            $this->call(DevUserSeeder::class);
        }
    }
}
