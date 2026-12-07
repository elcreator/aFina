<?php

use Elcreator\aFina\Database\IdentityCollation;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Refunds of Finance payments (Finance spec section 7): the mutable workflow over the immutable
 * `refund` rows of afina_transactions (type `refund`, a positive amount, parent_fact_id = the capture).
 * A row reserves its amount from `requested` until `failed`; `confirmed` links the journal fact.
 * Refunds made in the provider's dashboard have no operation, key or actor.
 *
 * Created only where afina_payments exists. Same conventions as the Finance tables migration:
 * idempotent, no foreign keys, signed BIGINT minor units and a no-op down().
 */
return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('afina_payments') || Schema::hasTable('afina_refunds')) {
            return;
        }

        $driver = Schema::getConnection()->getDriverName();

        Schema::create('afina_refunds', function (Blueprint $table) use ($driver) {
            $table->bigIncrements('id');
            $table->char('uuid', 36)->unique();
            $table->unsignedBigInteger('payment_id');
            $table->char('parent_fact_id', 36); // the capture returned
            $table->char('operation_id', 36)->nullable()->unique();
            $table->bigInteger('amount_minor');
            $table->char('currency', 3);
            $table->string('status', 16); // requested|pending|confirmed|failed|unknown
            IdentityCollation::apply($table->string('provider_refund_id', 191), $driver)->nullable();
            $table->char('fact_id', 36)->nullable(); // afina_transactions.fact_id once confirmed
            $table->string('reason', 255)->default('');
            $table->string('actor', 64)->nullable();
            IdentityCollation::apply($table->string('idempotency_key', 191), $driver)->nullable()->unique();
            $table->string('error_code', 64)->nullable();
            $table->json('line_allocations')->nullable();
            $table->timestamps(3);

            $table->index(['payment_id', 'status'], 'afina_refunds_payment');
            $table->index(['payment_id', 'provider_refund_id'], 'afina_refunds_provider_ref');
            $table->index(['status', 'updated_at'], 'afina_refunds_status');
        });
    }

    public function down(): void
    {
        // Intentionally empty: refund history is never dropped by a rollback.
    }
};
