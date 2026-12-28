<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * The FINANCE role, which maintains the budgets. audit_entries.actor_role does not get it on purpose:
 * Finance never acts on a request, so MySQL refuses such an entry.
 *
 * Rolling back refuses while a FINANCE user exists: there is no other role to give them. The two budget
 * migrations after this one are rolled back first; they refuse as soon as one budget exists, so only empty
 * tables are ever dropped, and migrating again restores them.
 */
return new class extends Migration
{
    public function up(): void
    {
        // SQLite is not a supported test target.
        if (DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE users MODIFY role ENUM('EMPLOYEE','PROCUREMENT','MANAGER','FINANCE') NOT NULL");
        }
    }

    public function down(): void
    {
        if (DB::table('users')->where('role', 'FINANCE')->exists()) {
            throw new RuntimeException('Cannot roll back: FINANCE users exist.');
        }

        if (DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE users MODIFY role ENUM('EMPLOYEE','PROCUREMENT','MANAGER') NOT NULL");
        }
    }
};
