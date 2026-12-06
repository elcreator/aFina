<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Consumer pause state for long service outages (ConsumerPauses), shared by every
 * delivery worker, and the consumer of each operator action so a consumer-level
 * action such as resume can be recorded. Idempotent, no foreign keys and a no-op
 * down(), for the same reasons as the kernel tables migration.
 */
return new class extends Migration {
    public function up(): void
    {
        // One row per consumer that ever waited; a row with paused_at null is not paused.
        if (!Schema::hasTable('afina_consumer_pauses')) {
            Schema::create('afina_consumer_pauses', function (Blueprint $table) {
                $table->string('consumer_id', 128)->primary();
                $table->unsignedInteger('waits')->default(0); // in a row since the last success
                $table->string('reason', 16)->nullable(); // wait code that paused it
                $table->timestamp('paused_at', 3)->nullable();
                $table->timestamp('probe_at', 3)->nullable();
                $table->unsignedInteger('deferred')->default(0); // since the last deferral summary
                $table->timestamp('deferred_logged_at', 3)->nullable();
                $table->timestamp('updated_at', 3)->nullable();
            });
        }

        // '' for actions on a delivery recorded before this column existed.
        if (!Schema::hasColumn('afina_delivery_actions', 'consumer_id')) {
            Schema::table('afina_delivery_actions', function (Blueprint $table) {
                $table->string('consumer_id', 128)->default('');
            });
        }
    }

    public function down(): void
    {
        // Intentionally empty: see the class comment.
    }
};
