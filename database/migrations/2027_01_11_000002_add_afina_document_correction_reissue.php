<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The correction a reservation was reissued as (CorrectionLedger::reissue()), so a retry is told from an unrelated
 * correction under the same key. Existing rows keep NULL.
 * Idempotent, no foreign keys and a no-op down(), for the same reasons as the kernel tables migration.
 */
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('afina_document_corrections') && !Schema::hasColumn('afina_document_corrections', 'reissued_as_id')) {
            Schema::table('afina_document_corrections', static fn (Blueprint $t) => $t->unsignedBigInteger('reissued_as_id')->nullable());
        }
    }

    public function down(): void
    {
        // Intentionally empty: see the class comment.
    }
};
