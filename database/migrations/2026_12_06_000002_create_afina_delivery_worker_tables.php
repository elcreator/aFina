<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tables for the delivery worker: the operator audit trail of redeliver/ignore
 * (R-12) and worker heartbeats for health (R-13). Idempotent, no foreign keys
 * and a no-op down(), for the same reasons as the kernel tables migration.
 */
return new class extends Migration {
    public function up(): void
    {
        // Append-only: one row per operator action on a delivery.
        if (!Schema::hasTable('afina_delivery_actions')) {
            Schema::create('afina_delivery_actions', function (Blueprint $table) {
                $table->char('id', 36)->primary();
                $table->char('delivery_id', 36);
                $table->string('action', 16); // redeliver|ignore
                $table->string('from_status', 16);
                $table->string('actor_id', 64);
                $table->string('reason', 500); // redacted
                $table->timestamp('created_at', 3)->nullable();

                $table->index('delivery_id');
            });
        }

        // One row per worker name, overwritten on every beat.
        if (!Schema::hasTable('afina_heartbeats')) {
            Schema::create('afina_heartbeats', function (Blueprint $table) {
                $table->string('worker', 64)->primary();
                $table->string('host', 191)->default('');
                $table->unsignedInteger('pid')->nullable();
                $table->timestamp('beat_at', 3)->nullable();
                $table->json('stats')->nullable();
            });
        }
    }

    public function down(): void
    {
        // Intentionally empty: see the class comment.
    }
};
