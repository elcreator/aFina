<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What the owner recorded about professional advice on a setting (Advice\AdviceNotes): that it was asked for, that the
 * owner was told something, or that a named adviser confirmed it with a reference. One row per statement, never
 * changed; the newest row of a scope is the one that counts, and a withdrawal is a row too. It lives apart from
 * `afina_setup_results`, which every run of the setup checks replaces.
 *
 * Re-runnable, no foreign keys, and a no-op down(): it is evidence, like the obligation marks.
 */
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('afina_advice_notes')) {
            return;
        }

        Schema::create('afina_advice_notes', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->char('scope_key', 64); // sha256 of the subject and the connection
            $table->string('subject', 320); // the setting id, `connection:zoho.gift_cards`
            $table->string('connection_id', 36)->default('');
            $table->string('state', 16); // awaiting_response, owner_reported, confirmed or withdrawn
            $table->string('role', 16)->default(''); // the kind of adviser asked, from the setup check
            $table->string('topic', 300)->nullable(); // the question as it read when this was recorded
            $table->string('adviser', 191)->nullable(); // as the owner named them: personal data, manager pages only
            $table->char('on_date', 10)->nullable(); // asked on, or advised on
            $table->string('note', 500)->nullable(); // personal data: manager pages only
            $table->string('evidence', 500)->nullable(); // a reference, such as a document number or a mail date
            $table->char('review_by', 10)->nullable();
            $table->char('fingerprint', 64)->nullable(); // of the setting's value then, never the value
            $table->string('actor', 64);
            $table->dateTime('created_at', 3);

            $table->index(['scope_key', 'id'], 'afina_advice_notes_scope');
        });
    }

    public function down(): void
    {
        // Intentionally empty: evidence is never dropped by a rollback.
    }
};
