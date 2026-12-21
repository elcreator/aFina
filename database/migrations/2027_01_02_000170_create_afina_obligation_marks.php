<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Who said that an obligation was done by hand (Obligations\ObligationMarks), with the reason and evidence they gave.
 * One row per statement; reopening ends it and keeps the row. `active_key` is set only while it stands, so the unique
 * index lets one statement stand per obligation and a repeated submit change nothing.
 *
 * Re-runnable, no foreign keys, and a no-op down(): it is accounting evidence, like the legal documents.
 */
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('afina_obligation_marks')) {
            return;
        }

        Schema::create('afina_obligation_marks', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->char('mark_key', 64); // sha256 of source and ref
            $table->char('active_key', 64)->nullable()->unique(); // = mark_key while it stands
            $table->string('source', 64);
            $table->text('ref');
            $table->string('state_at_mark', 16); // what the source said when a person closed it
            $table->string('reason', 500)->nullable(); // personal data: manager pages only
            $table->string('evidence', 500)->nullable();
            $table->string('actor', 64);
            $table->dateTime('created_at', 3);
            $table->dateTime('reopened_at', 3)->nullable();
            $table->string('reopened_by', 64)->nullable();
            $table->string('reopen_reason', 500)->nullable();

            $table->index(['mark_key', 'id'], 'afina_obligation_marks_key');
            $table->index(['source', 'reopened_at'], 'afina_obligation_marks_source');
        });
    }

    public function down(): void
    {
        // Intentionally empty: accounting evidence is never dropped by a rollback.
    }
};
