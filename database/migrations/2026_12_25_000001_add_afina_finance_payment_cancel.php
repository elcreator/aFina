<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Who asked to cancel a pending payment at its provider, when and why (Finance\Payments\PaymentCancels). Idempotent,
 * no foreign keys and a no-op down(), for the same reasons as the Finance tables migration.
 */
return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('afina_payments') || Schema::hasColumn('afina_payments', 'cancel_requested_at')) {
            return;
        }

        Schema::table('afina_payments', function (Blueprint $table) {
            $table->timestamp('cancel_requested_at', 3)->nullable();
            $table->string('cancel_requested_by', 191)->nullable();
            $table->text('cancel_reason')->nullable();
        });
    }

    public function down(): void
    {
        // Intentionally empty: see the class comment.
    }
};
