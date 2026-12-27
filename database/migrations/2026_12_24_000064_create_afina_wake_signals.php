<?php

use Elcreator\aFina\Database\IdentityCollation;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * K63b: non-event wakes of a subject (Parking::wakeKey()), numbered by the `wake_signals` counter, so a
 * delivery that parks on the subject after the wake still finds it (DeliveryWorker::syncWakes()).
 * Idempotent; down() keeps the table and the counter, which older code ignores.
 */
return new class extends Migration {
    public function up(): void
    {
        $driver = Schema::getConnection()->getDriverName();

        if (!Schema::hasTable('afina_wake_signals')) {
            Schema::create('afina_wake_signals', function (Blueprint $table) use ($driver) {
                $table->unsignedBigInteger('seq')->primary(); // the wake_signals counter value
                IdentityCollation::apply($table->string('subject_key', 323), $driver); // like afina_delivery_wakes
                $table->string('consumer_id', 128)->nullable(); // null: any consumer
                $table->timestamp('woken_at', 3)->useCurrent(); // for the cleanup only

                $table->index(['subject_key', 'seq'], 'afina_wake_signals_subject');
                $table->index('woken_at', 'afina_wake_signals_woken');
            });
        }

        DB::table('afina_sequences')->insertOrIgnore(['name' => 'wake_signals', 'value' => 0]);
    }

    public function down(): void
    {
    }
};
