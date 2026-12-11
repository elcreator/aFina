<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Money captured for a payment that had failed (expired, canceled, declined or replaced): when it was last captured
 * so, and the operator's review of it (Finance\Payments\LateCaptures). Earlier such captures are backfilled from the
 * payment's last change. Idempotent, no foreign keys and a no-op down(), for the same reasons as the Finance tables
 * migration.
 */
return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('afina_payments') || Schema::hasColumn('afina_payments', 'late_captured_at')) {
            return;
        }

        Schema::table('afina_payments', function (Blueprint $table) {
            $table->timestamp('late_captured_at', 3)->nullable();
            $table->timestamp('late_capture_reviewed_at', 3)->nullable();
            $table->string('late_capture_reviewed_by', 191)->nullable();
            $table->string('late_capture_review', 16)->nullable();
            $table->text('late_capture_review_reason')->nullable();
            $table->index(['late_captured_at', 'id'], 'afina_payments_late_capture');
        });

        DB::table('afina_payments')->where('captured_minor', '>', 0)
            // failure_code alone: a create rejection stored before failure_outcome existed.
            ->where(static fn ($q) => $q->whereNotNull('failure_outcome')->orWhereNotNull('failure_fact_id')->orWhereNotNull('failure_code'))
            ->update(['late_captured_at' => DB::raw('updated_at')]);
    }

    public function down(): void
    {
        // Intentionally empty: see the class comment.
    }
};
