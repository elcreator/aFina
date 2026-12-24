<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What people decided about the corrections of documents (Documents\Corrections\CorrectionDecisions): who, what, how much,
 * and the note they may leave.
 * Idempotent, no foreign keys and a no-op down(), for the same reasons as the kernel tables migration.
 */
return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('afina_document_correction_decisions')) {
            Schema::create('afina_document_correction_decisions', static function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->char('uuid', 36)->unique();
                $table->unsignedBigInteger('correction_id');
                $table->string('action', 16); // settle|record|abandon
                $table->unsignedBigInteger('settlement_id')->nullable(); // settle: the settlement recorded
                $table->bigInteger('amount_minor');
                $table->char('currency', 3);
                $table->string('reason_code', 64)->nullable();
                $table->string('evidence', 191)->nullable();
                $table->string('note', 500)->nullable(); // NULL when the person left none, or an erasure removed it
                $table->string('actor', 64);
                $table->dateTime('created_at', 3);

                $table->index(['correction_id'], 'afina_correction_decisions_correction');
            });
        }
    }

    public function down(): void
    {
        // Intentionally empty: see the class comment.
    }
};
