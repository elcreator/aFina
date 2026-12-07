<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * When the OperationRunner last handed an operation to its effect, so a recovery can tell how long
 * a request sent then may still be in flight. Idempotent, no foreign keys and a no-op down(), as the
 * kernel tables migration.
 */
return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('afina_operations') || Schema::hasColumn('afina_operations', 'last_dispatched_at')) {
            return;
        }

        Schema::table('afina_operations', function (Blueprint $table) {
            $table->timestamp('last_dispatched_at', 3)->nullable();
        });
    }

    public function down(): void
    {
        // Intentionally empty: see the class comment.
    }
};
