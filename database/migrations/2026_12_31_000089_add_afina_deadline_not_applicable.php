<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Since when and why a package says that a document deadline it set no longer applies (DocumentRegistry::noLongerApplies()).
 * Re-runnable; a no-op down(), as for the table.
 */
return new class extends Migration {
    public function up(): void
    {
        foreach (['not_applicable_at', 'not_applicable_code'] as $column) {
            if (Schema::hasTable('afina_document_deadlines') && !Schema::hasColumn('afina_document_deadlines', $column)) {
                Schema::table('afina_document_deadlines', static function (Blueprint $table) use ($column) {
                    ($column === 'not_applicable_at' ? $table->dateTime($column, 3) : $table->string($column, 64))->nullable();
                });
            }
        }
    }

    public function down(): void
    {
        // Intentionally empty: the watch state belongs to legal documents, which are never dropped by a rollback.
    }
};
