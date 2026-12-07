<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * How a payment failed (PaymentFailed's outcome: failure, expired, canceled or rejected), so the
 * failed attempts limit counts only declines and refusals, never abandoned checkouts. Idempotent,
 * no foreign keys and a no-op down(), for the same reasons as the Finance tables migration.
 */
return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('afina_payments') || Schema::hasColumn('afina_payments', 'failure_outcome')) {
            return;
        }

        Schema::table('afina_payments', function (Blueprint $table) {
            $table->string('failure_outcome', 16)->nullable();
        });
    }

    public function down(): void
    {
        // Intentionally empty: see the class comment.
    }
};
