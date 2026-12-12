<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A payment whose capture answer could not be recorded (`capture_error`): since when, a counter of such errors that
 * names the review, and the operator's review of it (Finance\Payments\CaptureErrors). Idempotent, no foreign keys and
 * a no-op down(), for the same reasons as the Finance tables migration.
 */
return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('afina_payments') || Schema::hasColumn('afina_payments', 'capture_error_at')) {
            return;
        }

        Schema::table('afina_payments', function (Blueprint $table) {
            $table->timestamp('capture_error_at', 3)->nullable();
            $table->unsignedInteger('capture_error_seq')->default(0);
            $table->timestamp('capture_error_reviewed_at', 3)->nullable();
            $table->string('capture_error_reviewed_by', 191)->nullable();
            $table->string('capture_error_review', 16)->nullable();
            $table->text('capture_error_review_reason')->nullable();
            $table->index(['capture_error_at', 'id'], 'afina_payments_capture_error');
        });
    }

    public function down(): void
    {
        // Intentionally empty: see the class comment.
    }
};
