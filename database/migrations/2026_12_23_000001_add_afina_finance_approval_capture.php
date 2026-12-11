<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The capture a payment owes after the payer approved it at the provider (FactKind::APPROVED): `capture_due_at` is
 * when afina:finance:recover tries next (null: nothing owed), `capture_attempts` counts tries without a result for the
 * backoff, `capture_not_approved` the not-approved answers in a row (dropped at a limit), `capture_error` keeps why a capture answer could not be recorded. Idempotent, no foreign keys and a no-op
 * down(), for the same reasons as the Finance tables migration.
 */
return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('afina_payments') || Schema::hasColumn('afina_payments', 'capture_due_at')) {
            return;
        }

        Schema::table('afina_payments', function (Blueprint $table) {
            $table->dateTime('capture_due_at')->nullable()->index();
            $table->unsignedInteger('capture_attempts')->default(0);
            $table->unsignedInteger('capture_not_approved')->default(0);
            $table->string('capture_error', 64)->nullable();
        });
    }

    public function down(): void
    {
        // Intentionally empty: see the class comment.
    }
};
