<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Backoff of the refund lookups `afina:finance:recover` makes for providers with ReportsRefunds, and the index that
 * finds recently captured payments. Idempotent, no foreign keys and a no-op down(), for the same reasons as the
 * Finance tables migration.
 */
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('afina_transactions') && !Schema::hasIndex('afina_transactions', 'afina_transactions_type')) {
            Schema::table('afina_transactions', function (Blueprint $table) {
                $table->index(['type', 'occurred_at', 'payment_id'], 'afina_transactions_type');
            });
        }

        if (!Schema::hasTable('afina_payments') || Schema::hasColumn('afina_payments', 'refund_scan_next_at')) {
            return;
        }

        Schema::table('afina_payments', function (Blueprint $table) {
            $table->unsignedInteger('refund_scan_attempts')->default(0);
            $table->timestamp('refund_scan_next_at', 3)->nullable();
            $table->index(['status', 'refund_scan_next_at', 'id'], 'afina_payments_refund_scan');
        });
    }

    public function down(): void
    {
        // Intentionally empty: see the class comment.
    }
};
