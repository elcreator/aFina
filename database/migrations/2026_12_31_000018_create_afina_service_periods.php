<?php

use Elcreator\aFina\Database\IdentityCollation;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Service periods (ServicePeriods\ServicePeriodRegistry), one row per interval sold, ended or credited, and the list a
 * legal document states. `data` is the whole entry; the other columns repeat what is searched by. Not to be confused
 * with the accounting periods of Periods\PeriodRegistry.
 *
 * Re-runnable: the table and the column are created only when missing. No foreign keys, and a no-op down(): this is
 * accounting evidence, like the legal documents.
 */
return new class extends Migration {
    public function up(): void
    {
        $driver = Schema::getConnection()->getDriverName();

        if (!Schema::hasTable('afina_service_periods')) {
            Schema::create('afina_service_periods', function (Blueprint $table) use ($driver) {
                $table->bigIncrements('id');
                $table->string('environment', 16);
                $table->string('connection_id', 64)->default('');
                $table->string('source', 64);
                IdentityCollation::apply($table->string('period_id', 191), $driver);
                $table->string('original_source', 64)->nullable();
                IdentityCollation::apply($table->string('original_id', 191), $driver)->nullable();
                IdentityCollation::apply($table->string('subscription_id', 191), $driver)->nullable();
                // Calendar days in the time zone of the source; NULL: unknown, for ends_on also open.
                $table->date('starts_on')->nullable();
                $table->date('ends_on')->nullable();
                $table->string('commerce_source', 64)->nullable();
                $table->string('order_local_type', 66)->nullable();
                IdentityCollation::apply($table->string('order_local_id', 191), $driver)->nullable();
                $table->text('data'); // JSON: ServicePeriod::toArray()
                $table->dateTime('recorded_at', 3); // UTC
                $table->dateTime('completed_at', 3)->nullable(); // UTC, when an unknown fact was last filled in

                $table->unique(['environment', 'connection_id', 'source', 'period_id'], 'afina_service_periods_identity');
                $table->index(['environment', 'connection_id', 'original_source', 'original_id'], 'afina_service_periods_original');
                $table->index(['environment', 'source', 'subscription_id'], 'afina_service_periods_subscription');
                $table->index(['order_local_id', 'commerce_source'], 'afina_service_periods_order');
                $table->index(['environment', 'ends_on'], 'afina_service_periods_end');
            });
        }

        if (Schema::hasTable('afina_documents') && !Schema::hasColumn('afina_documents', 'service_periods')) {
            Schema::table('afina_documents', function (Blueprint $table) {
                $table->text('service_periods')->nullable(); // JSON list; NULL: the issuing system told nothing
            });
        }
    }

    public function down(): void
    {
        // Intentionally empty: accounting evidence is never dropped by a rollback.
    }
};
