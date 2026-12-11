<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Backoff of the pending payment status lookups `afina:finance:recover` makes for providers with
 * ReportsPaymentStatus. Idempotent, no foreign keys and a no-op down(), for the same reasons as the
 * Finance tables migration.
 */
return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('afina_payments') || Schema::hasColumn('afina_payments', 'poll_next_at')) {
            return;
        }

        Schema::table('afina_payments', function (Blueprint $table) {
            $table->unsignedInteger('poll_attempts')->default(0);
            $table->timestamp('poll_next_at', 3)->nullable();
            $table->index(['status', 'poll_next_at', 'id'], 'afina_payments_poll');
        });
    }

    public function down(): void
    {
        // Intentionally empty: see the class comment.
    }
};
