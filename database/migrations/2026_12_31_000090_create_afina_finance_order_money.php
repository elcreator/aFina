<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row per order whose money changed or was asked about (Finance\Payments\OrderMoneyLock). Idempotent, no foreign
 * keys and a no-op down(), for the same reasons as the kernel tables migration.
 */
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('afina_order_money')) {
            return;
        }

        Schema::create('afina_order_money', function (Blueprint $table) {
            $table->char('order_key', 64)->primary(); // sha256 of environment, source, type and id
            $table->text('payment_ids')->nullable(); // JSON list of afina_payments.id submitted or captured
            $table->text('capture_ids')->nullable(); // JSON list of afina_transactions.fact_id
            $table->timestamps();
        });
    }

    public function down(): void
    {
        // Intentionally empty: see the class comment.
    }
};
