<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What a hint may bring a waiting retry forward to: `retry_floor_at` is the earliest time the last outcome allows (a
 * Retry-After, a deferral), `bring_forward_at` the wish of a hint that arrived while the job ran. A null floor, as on
 * rows from before this migration, is unknown, and such a retry keeps its time. Idempotent, no foreign keys and a
 * no-op down(), for the same reasons as the kernel tables migration.
 */
return new class extends Migration {
    public function up(): void
    {
        foreach (['retry_floor_at', 'bring_forward_at'] as $column) {
            if (!Schema::hasColumn('afina_jobs', $column)) {
                Schema::table('afina_jobs', function (Blueprint $table) use ($column) {
                    $table->timestamp($column, 3)->nullable();
                });
            }
        }
    }

    public function down(): void
    {
        // Intentionally empty: see the class comment.
    }
};
