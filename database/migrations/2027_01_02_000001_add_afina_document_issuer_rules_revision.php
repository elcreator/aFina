<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The version of the rules for who issues invoices (Settings history, kind `document_issuers`) each decision about an
 * order was made by, and the one an operator's decision replaced. Existing rows keep NULL: which version decided them
 * is not known. The rules themselves stay where they are; their first version is recorded when they are next read.
 * Idempotent, no foreign keys and a no-op down(), for the same reasons as the kernel tables migration.
 */
return new class extends Migration {
    public function up(): void
    {
        foreach (['afina_document_issuers' => 'rules_revision', 'afina_document_issuer_actions' => 'from_rules_revision'] as $table => $column) {
            if (Schema::hasTable($table) && !Schema::hasColumn($table, $column)) {
                Schema::table($table, static fn (Blueprint $t) => $t->unsignedInteger($column)->nullable());
            }
        }
    }

    public function down(): void
    {
        // Intentionally empty: see the class comment.
    }
};
