<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The remedy of a dead job in its own column, as for deliveries (Remedy): a translation key or
 * plain text, translated when shown instead of being appended to last_error. Idempotent, no
 * foreign keys and a no-op down(), for the same reasons as the kernel tables migration.
 */
return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasColumn('afina_jobs', 'remedy')) {
            Schema::table('afina_jobs', function (Blueprint $table) {
                $table->string('remedy', 500)->nullable();
            });
        }
    }

    public function down(): void
    {
        // Intentionally empty: see the class comment.
    }
};
