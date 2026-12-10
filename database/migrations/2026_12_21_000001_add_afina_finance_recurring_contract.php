<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * K51b: the caller's own key and the order lines of a refund of afina_payments (afina_refunds.request_key, lines), and the trial end
 * and the unpaid update invoice of a subscription (afina_subscriptions.trial_ends_at, pending_update_*).
 *
 * Nullable columns only, so it runs on any existing install; rows of earlier versions keep their values. Same
 * conventions as the Finance tables migration: idempotent, no foreign keys and a no-op down().
 */
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('afina_refunds') && !Schema::hasColumn('afina_refunds', 'request_key')) {
            Schema::table('afina_refunds', function (Blueprint $table) {
                $table->string('request_key', 191)->nullable(); // RefundInstruction::$idempotencyKey as the caller gave it
                $table->text('lines')->nullable(); // JSON list of PaymentLine arrays the refund names
            });
        }

        if (Schema::hasTable('afina_subscriptions') && !Schema::hasColumn('afina_subscriptions', 'trial_ends_at')) {
            Schema::table('afina_subscriptions', function (Blueprint $table) {
                $table->dateTime('trial_ends_at', 3)->nullable();
                $table->string('pending_update_price_ref', 191)->nullable();
                $table->string('pending_update_invoice_ref', 128)->nullable();
            });
        }
    }

    public function down(): void
    {
        // Intentionally empty: refund and subscription data are never dropped by a rollback.
    }
};
