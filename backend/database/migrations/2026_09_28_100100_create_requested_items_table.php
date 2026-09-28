<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('requested_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('purchase_request_id')->constrained('purchase_requests')->restrictOnDelete();
            // Nullable: draft items may be incomplete. Every item must be complete at submit.
            $table->string('description', 500)->nullable();
            $table->unsignedInteger('quantity')->nullable();
        });

        // Enforced by MySQL >= 8.0.16. SQLite is not a supported test target.
        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE requested_items ADD CONSTRAINT requested_items_quantity_positive CHECK (quantity IS NULL OR quantity >= 1)');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('requested_items');
    }
};
