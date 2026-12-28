<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * The department a user works in. Every EMPLOYEE has one; other roles need none.
 *
 * Backfill: existing Employees join one department, "General", created only if there are any. The
 * real one is not known here. updated_at is not changed: nothing a user did.
 *
 * Rolling back forgets who works where; migrating again puts every Employee in "General".
 *
 * SQL NULL: role is NOT NULL and IS NOT NULL is never UNKNOWN, so the CHECK is TRUE or FALSE.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->foreignId('department_id')->nullable()->after('role')
                ->constrained('departments')->restrictOnDelete();
        });

        $employees = DB::table('users')->where('role', 'EMPLOYEE');

        if ($employees->exists()) {
            $general = DB::table('departments')->insertGetId(['name' => 'General', 'created_at' => now(), 'updated_at' => now()]);
            $employees->update(['department_id' => $general]);
        }

        // Enforced by MySQL >= 8.0.16. SQLite is not a supported test target.
        if (DB::getDriverName() === 'mysql') {
            DB::statement(<<<'SQL'
                ALTER TABLE users ADD CONSTRAINT users_employee_department CHECK (
                    role <> 'EMPLOYEE' OR department_id IS NOT NULL
                )
                SQL);
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE users DROP CHECK users_employee_department');
        }

        Schema::table('users', function (Blueprint $table) {
            $table->dropConstrainedForeignId('department_id');
        });
    }
};
