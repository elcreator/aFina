<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Why an issued correction was taken back after the issuer voided its correcting document, and who did it
 * (CorrectionLedger::withdraw()). The correction's own reason and actor stay as they were. Existing rows keep NULL.
 * Idempotent, no foreign keys and a no-op down(), for the same reasons as the kernel tables migration.
 */
return new class extends Migration {
    public function up(): void
    {
        foreach (['withdrawn_reason', 'withdrawn_by'] as $column) {
            if (Schema::hasTable('afina_document_corrections') && !Schema::hasColumn('afina_document_corrections', $column)) {
                Schema::table('afina_document_corrections', static fn (Blueprint $t) => $t->string($column, 64)->nullable());
            }
        }
    }

    public function down(): void
    {
        // Intentionally empty: see the class comment.
    }
};
