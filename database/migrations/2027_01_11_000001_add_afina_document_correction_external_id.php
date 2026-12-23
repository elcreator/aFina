<?php

use Elcreator\aFina\Database\IdentityCollation;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The external id a reserved correction's correcting document will have (Correction::$documentExternalId), so the
 * document is not counted apart from its reservation once recorded. Existing rows keep NULL.
 * Idempotent, no foreign keys and a no-op down(), for the same reasons as the kernel tables migration.
 */
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('afina_document_corrections') && !Schema::hasColumn('afina_document_corrections', 'document_external_id')) {
            $driver = Schema::getConnection()->getDriverName();
            Schema::table('afina_document_corrections', static fn (Blueprint $t) => IdentityCollation::apply($t->string('document_external_id', 191)->nullable(), $driver));
        }
    }

    public function down(): void
    {
        // Intentionally empty: see the class comment.
    }
};
