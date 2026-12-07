<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Where a pending payment stands: `awaiting_customer` once the provider opened it (the customer
 * may only have seen the payment page), `processing` once the provider reported the customer
 * finished and money is on its way (a submitted SEPA mandate). Idempotent, no foreign keys and a
 * no-op down(), for the same reasons as the Finance tables migration.
 */
return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('afina_payments') || Schema::hasColumn('afina_payments', 'pending_stage')) {
            return;
        }

        Schema::table('afina_payments', function (Blueprint $table) {
            $table->string('pending_stage', 32)->nullable();
        });
    }

    public function down(): void
    {
        // Intentionally empty: see the class comment.
    }
};
