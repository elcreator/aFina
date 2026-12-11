<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ExecutionContext accepts correlation ids of up to 64 bytes, so the transaction column holds that many and is not padded
 * like a fixed-width char. Idempotent and a no-op down(), as the kernel tables migration.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('afina_transactions', function (Blueprint $table) {
            $table->string('correlation_id', 64)->change();
        });
    }

    public function down(): void
    {
        // Intentionally empty: see the class comment.
    }
};
