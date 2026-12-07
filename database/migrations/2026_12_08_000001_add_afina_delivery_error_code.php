<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The code at the head of a delivery's error (ErrorCode) in its own indexed column, so deliveries
 * are filtered by it instead of by a LIKE on last_error. Older rows keep it null and are parsed
 * when shown. Idempotent, no foreign keys and a no-op down(), for the same reasons as the kernel
 * tables migration.
 */
return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasColumn('afina_deliveries', 'error_code')) {
            Schema::table('afina_deliveries', function (Blueprint $table) {
                $table->string('error_code', 64)->nullable();
                $table->index('error_code', 'afina_deliveries_error_code');
            });
        }
    }

    public function down(): void
    {
        // Intentionally empty: see the class comment.
    }
};
