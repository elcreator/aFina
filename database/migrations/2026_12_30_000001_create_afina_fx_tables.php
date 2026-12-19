<?php

use Elcreator\aFina\Database\IdentityCollation;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Exchange-rate evidence (Fx\FxRegistry): one entry per accounting event and purpose, its revisions (append-only:
 * a later or approved rate is a new row) and the reviews opened for it with the operator's decisions.
 *
 * Re-runnable: each table is created only when missing. No foreign keys, and a no-op down(): this is accounting
 * evidence, like the legal documents.
 */
return new class extends Migration {
    public function up(): void
    {
        $driver = Schema::getConnection()->getDriverName();

        if (!Schema::hasTable('afina_fx_entries')) {
            Schema::create('afina_fx_entries', function (Blueprint $table) use ($driver) {
                $table->bigIncrements('id');
                $table->char('uuid', 36)->unique();
                $table->string('provider', 64);
                $table->string('connection_id', 64)->default('');
                $table->string('environment', 16);
                $table->string('purpose', 16);
                IdentityCollation::apply($table->string('event_key', 191), $driver);
                $table->string('document_id', 36)->nullable();
                $table->string('payment_id', 191)->nullable();
                $table->text('orders')->nullable(); // JSON list of subjects, woken by a decision
                $table->unsignedBigInteger('settles_id')->nullable();
                $table->unsignedInteger('settles_seq')->nullable(); // order in which parts of the target were settled
                $table->unsignedBigInteger('corrects_id')->nullable();
                $table->bigInteger('applied_minor')->nullable(); // of the current revision, in the target's original currency; negative for money out
                $table->unsignedInteger('current_revision')->nullable();
                $table->string('review_code', 40)->nullable(); // of the open review
                $table->string('decision', 32)->nullable(); // the operator's, while it fits the current revision
                $table->timestamps(3);

                $table->unique(['provider', 'connection_id', 'environment', 'purpose', 'event_key'], 'afina_fx_entries_event');
                $table->index(['settles_id', 'settles_seq'], 'afina_fx_entries_settles');
                $table->index(['corrects_id'], 'afina_fx_entries_corrects');
                $table->index(['document_id'], 'afina_fx_entries_document');
                $table->index(['payment_id'], 'afina_fx_entries_payment');
            });
        }

        if (!Schema::hasTable('afina_fx_revisions')) {
            Schema::create('afina_fx_revisions', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('entry_id');
                $table->unsignedInteger('revision');
                $table->string('status', 16); // current, proposed, superseded, rejected
                $table->string('origin', 16); // reported, operator, corrected
                $table->text('data'); // JSON: the content in effect with this revision
                $table->text('reported')->nullable(); // JSON: exactly what the package reported
                $table->string('reported_hash', 80)->nullable();
                $table->string('as_of', 24)->nullable(); // RFC 3339 UTC, the source's time of the report
                $table->boolean('late')->default(false); // older than the newest report when it came: evidence only
                $table->string('actor', 191)->nullable();
                $table->string('reason', 500)->nullable();
                $table->dateTime('created_at', 3)->nullable();

                $table->unique(['entry_id', 'revision'], 'afina_fx_revisions_revision');
            });
        }

        if (!Schema::hasTable('afina_fx_reviews')) {
            Schema::create('afina_fx_reviews', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('entry_id');
                $table->unsignedInteger('revision');
                $table->string('code', 40);
                $table->text('findings'); // JSON: code => numbers
                $table->string('findings_hash', 80);
                $table->dateTime('opened_at', 3);
                $table->dateTime('closed_at', 3)->nullable();
                $table->string('action', 32)->nullable();
                $table->string('actor', 191)->nullable();
                $table->string('reason', 500)->nullable();

                $table->index(['closed_at', 'opened_at'], 'afina_fx_reviews_open');
                $table->index(['entry_id', 'closed_at'], 'afina_fx_reviews_entry');
            });
        }
    }

    public function down(): void
    {
        // Intentionally empty: exchange-rate evidence is never dropped by a rollback.
    }
};
