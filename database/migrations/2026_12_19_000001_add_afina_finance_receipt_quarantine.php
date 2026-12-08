<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * K49: operator control of quarantined Finance webhook receipts (when a receipt went into quarantine, its replays
 * and who dismissed it, why and when; status `dismissed`), and the provider sequence that breaks a tie between two
 * subscription states observed at the same instant (afina_subscriptions.sequence).
 *
 * Nullable columns and a plain index only, so it runs on any existing install; rows of earlier versions keep their
 * values. Same conventions as the Finance tables migration: idempotent, no foreign keys and a no-op down().
 */
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('afina_finance_webhook_receipts') && !Schema::hasColumn('afina_finance_webhook_receipts', 'quarantined_at')) {
            Schema::table('afina_finance_webhook_receipts', function (Blueprint $table) {
                $table->timestamp('quarantined_at', 3)->nullable();
                $table->unsignedInteger('replays')->default(0);
                $table->timestamp('replayed_at', 3)->nullable();
                $table->string('replayed_by', 64)->nullable();
                $table->timestamp('dismissed_at', 3)->nullable();
                $table->string('dismissed_by', 64)->nullable();
                $table->string('dismiss_reason', 500)->nullable();
                $table->index(['status', 'id'], 'afina_finance_webhook_receipts_status');
            });
        }

        if (Schema::hasTable('afina_subscriptions') && !Schema::hasColumn('afina_subscriptions', 'sequence')) {
            Schema::table('afina_subscriptions', function (Blueprint $table) {
                $table->unsignedBigInteger('sequence')->nullable();
            });
        }
    }

    public function down(): void
    {
        // Intentionally empty: receipts and their operator trail are never dropped by a rollback.
    }
};
