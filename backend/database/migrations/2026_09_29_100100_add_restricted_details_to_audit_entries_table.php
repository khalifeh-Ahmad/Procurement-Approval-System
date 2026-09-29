<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Forwarding slice: the FORWARDED entry's historical snapshot (selected quotation id, supplier name,
 * amount, currency, recommendation reason, quotation revision). Staff-only (AC6.2): Employee
 * responses never contain it and the Employee path does not select it.
 *
 * A copy, not a reference: it keeps what Procurement recommended even if names or rows change later.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('audit_entries', function (Blueprint $table) {
            $table->json('restricted_details')->nullable()->after('note');
        });

        // Enforced by MySQL >= 8.0.16: every FORWARDED entry has a snapshot, no other entry has one.
        if (DB::getDriverName() === 'mysql') {
            DB::statement(<<<'SQL'
                ALTER TABLE audit_entries ADD CONSTRAINT audit_entries_restricted_details_forwarded_only
                CHECK ((event = 'FORWARDED') = (restricted_details IS NOT NULL))
                SQL);
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE audit_entries DROP CHECK audit_entries_restricted_details_forwarded_only');
        }

        Schema::table('audit_entries', function (Blueprint $table) {
            $table->dropColumn('restricted_details');
        });
    }
};
