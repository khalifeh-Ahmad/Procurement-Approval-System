<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * The department a request was submitted for: a copy of its owner's department, taken at submission
 * and never changed after it (moving the Employee later does not move the request).
 *
 * Backfill: SUBMITTED requests get their owner's department. DRAFT has none yet. PENDING_APPROVAL,
 * APPROVED and REJECTED stay NULL, which means submitted before departments existed: their history
 * is not rewritten. updated_at is not changed: nothing a user did.
 *
 * Rolling back refuses once a forwarded or decided request has a department. It does forget the one on
 * SUBMITTED requests: migrating again copies their owner's department at that time. Accepted, because
 * Artisan rolls back only the isolated test database.
 *
 * Deployment: the application code that writes this column and this migration go together (run it in
 * maintenance mode). Code that submits without it is refused by the CHECK below.
 *
 * Not enforced here (needs another table or a previous value): that the department was the owner's
 * when submitting, and that it never changes. SubmitRequest is the only code that writes it.
 *
 * SQL NULL: status is NOT NULL and the IS [NOT] NULL tests are never UNKNOWN, so each branch is TRUE
 * or FALSE.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('purchase_requests', function (Blueprint $table) {
            $table->foreignId('department_id')->nullable()->after('owner_id')
                ->constrained('departments')->restrictOnDelete();
        });

        DB::table('purchase_requests')
            ->join('users', 'users.id', '=', 'purchase_requests.owner_id')
            ->where('purchase_requests.status', 'SUBMITTED')
            ->update(['purchase_requests.department_id' => DB::raw('users.department_id')]);

        // Enforced by MySQL >= 8.0.16. SQLite is not a supported test target.
        if (DB::getDriverName() === 'mysql') {
            DB::statement(<<<'SQL'
                ALTER TABLE purchase_requests ADD CONSTRAINT purchase_requests_department_state CHECK (
                    (status = 'DRAFT' AND department_id IS NULL)
                    OR
                    (status = 'SUBMITTED' AND department_id IS NOT NULL)
                    OR
                    status IN ('PENDING_APPROVAL', 'APPROVED', 'REJECTED')
                )
                SQL);
        }
    }

    public function down(): void
    {
        // up() never gives a request past SUBMITTED a department, so this would be lost for good.
        $irreversible = DB::table('purchase_requests')
            ->whereNotIn('status', ['DRAFT', 'SUBMITTED'])
            ->whereNotNull('department_id')
            ->exists();

        if ($irreversible) {
            throw new RuntimeException('Cannot roll back: forwarded or decided requests with a department exist.');
        }

        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE purchase_requests DROP CHECK purchase_requests_department_state');
        }

        Schema::table('purchase_requests', function (Blueprint $table) {
            $table->dropConstrainedForeignId('department_id');
        });
    }
};
