<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Delivery lanes (DeliveryLane): existing and fan-out rows are `live`, catch-up rows are
 * `history`. The history lane of each consumer has its own pause, throttle slot and a
 * slow-down after partial deferrals, next to the consumer's pause state. Idempotent, no
 * foreign keys and a no-op down(), for the same reasons as the kernel tables migration.
 */
return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasColumn('afina_deliveries', 'lane')) {
            Schema::table('afina_deliveries', function (Blueprint $table) {
                $table->string('lane', 8)->default('live'); // live|history
                $table->index(['consumer_id', 'lane', 'status'], 'afina_deliveries_lane');
            });
        }

        if (!Schema::hasColumn('afina_consumer_pauses', 'history_paused_at')) {
            Schema::table('afina_consumer_pauses', function (Blueprint $table) {
                $table->timestamp('history_paused_at', 3)->nullable(); // operator pause of the history lane
                $table->timestamp('history_next_at', 3)->nullable(); // next history batch not before
                $table->timestamp('slow_until', 3)->nullable(); // no claims before, after a partial deferral
            });
        }
    }

    public function down(): void
    {
        // Intentionally empty: see the class comment.
    }
};
