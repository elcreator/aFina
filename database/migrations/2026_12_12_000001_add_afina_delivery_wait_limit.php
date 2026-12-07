<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The wait allowance of a delivery (`delivery.wait_limit`): how many waits of its own it had (`waits`;
 * deferred or no receipt, never a service outage) and when the first of them was (`first_wait_at`),
 * both since it was last queued by an operator.
 * Idempotent, no foreign keys and a no-op down(), for the same reasons as the kernel tables migration.
 */
return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasColumn('afina_deliveries', 'waits')) {
            Schema::table('afina_deliveries', function (Blueprint $table) {
                $table->unsignedInteger('waits')->default(0);
            });
        }

        if (!Schema::hasColumn('afina_deliveries', 'first_wait_at')) {
            Schema::table('afina_deliveries', function (Blueprint $table) {
                $table->timestamp('first_wait_at')->nullable();
            });
        }
    }

    public function down(): void
    {
        // Intentionally empty: see the class comment.
    }
};
