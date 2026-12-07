<?php

use Carbon\Carbon;
use Elcreator\aFina\Database\IdentityCollation;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Parked deliveries (DeliveryOutcome::park()): what a delivery waits for and until when, the index
 * of subjects whose new events wake it (`afina_delivery_wakes`), and the scope and count of bulk
 * operator actions. Idempotent and without foreign keys, for the same reasons as the kernel tables
 * migration.
 *
 * down() keeps every column and audit row, but hands parked deliveries back to code that does not
 * know `parked`: they become `retry`, due at once, and the wake index (derived data) is dropped.
 */
return new class extends Migration {
    public function up(): void
    {
        $driver = Schema::getConnection()->getDriverName();

        if (!Schema::hasColumn('afina_deliveries', 'park_code')) {
            Schema::table('afina_deliveries', function (Blueprint $table) {
                $table->string('park_code', 64)->nullable();
                $table->string('park_reason', 500)->nullable(); // redacted
                $table->json('wake_on')->nullable();
                $table->timestamp('parked_at', 3)->nullable(); // first park since the delivery was last queued
                $table->timestamp('parked_until', 3)->nullable(); // the park deadline
                $table->unsignedInteger('park_checks')->default(0); // safety rechecks so far
                $table->index('park_code', 'afina_deliveries_park_code');
            });
        }

        if (!Schema::hasTable('afina_delivery_wakes')) {
            Schema::create('afina_delivery_wakes', function (Blueprint $table) use ($driver) {
                IdentityCollation::apply($table->string('subject_key', 323), $driver); // like afina_events.aggregate_key
                $table->char('delivery_id', 36);

                $table->primary(['subject_key', 'delivery_id'], 'afina_delivery_wakes_primary');
                $table->index('delivery_id', 'afina_delivery_wakes_delivery');
            });
        }

        if (!Schema::hasColumn('afina_delivery_actions', 'affected')) {
            Schema::table('afina_delivery_actions', function (Blueprint $table) {
                $table->unsignedInteger('affected')->nullable(); // deliveries a bulk action changed
                $table->string('scope', 500)->nullable(); // the filters of a bulk action
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('afina_deliveries', 'park_code')) {
            DB::table('afina_deliveries')->where('status', 'parked')->update(['status' => 'retry', 'next_at' => Carbon::now(), 'updated_at' => Carbon::now()]);
        }

        Schema::dropIfExists('afina_delivery_wakes');
    }
};
