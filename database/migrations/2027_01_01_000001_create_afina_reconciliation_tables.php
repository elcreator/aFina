<?php

use Elcreator\aFina\Database\IdentityCollation;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * How linked entities stand to their external side (Reconciliation\Reconciliation): one record per external entity,
 * what either side looked like and what was agreed (a change is a new row), the history with the decisions, and the
 * reviews.
 *
 * Re-runnable: each table is created only when missing. No foreign keys, and a no-op down(): this is accounting
 * evidence, like the legal documents.
 */
return new class extends Migration {
    public function up(): void
    {
        $driver = Schema::getConnection()->getDriverName();

        if (!Schema::hasTable('afina_reconciliations')) {
            Schema::create('afina_reconciliations', function (Blueprint $table) use ($driver) {
                $table->bigIncrements('id');
                $table->char('uuid', 36)->unique();
                $table->char('identity_hash', 64)->unique(); // of the six columns below, which are too long for one index
                $table->string('provider', 64);
                $table->string('connection_id', 36)->default('');
                $table->string('environment', 16);
                IdentityCollation::apply($table->string('organization', 64)->default(''), $driver);
                $table->string('entity_type', 32);
                IdentityCollation::apply($table->string('stable_id', 191), $driver);
                $table->string('local_source', 64)->nullable();
                $table->string('local_type', 64)->nullable();
                IdentityCollation::apply($table->string('local_id', 191)->nullable(), $driver);
                $table->unsignedInteger('revision')->default(0); // of the last log row
                $table->unsignedBigInteger('log_id')->default(0); // that row: what was read before it is stale
                $table->string('classification', 16)->nullable(); // null: never compared
                $table->text('comparison')->nullable(); // JSON without values
                $table->unsignedBigInteger('local_observation_id')->nullable();
                $table->unsignedBigInteger('external_observation_id')->nullable();
                $table->unsignedBigInteger('baseline_id')->nullable();
                $table->string('local_revision', 191)->nullable(); // the sides' own, of the last reading
                $table->string('external_revision', 191)->nullable();
                $table->string('review_code', 40)->nullable(); // of the open review
                $table->unsignedBigInteger('decision_id')->nullable(); // log row of the decision that stands on it
                $table->string('write_key', 191)->nullable(); // an export is on its way
                $table->string('write_until', 24)->nullable(); // RFC 3339 UTC
                $table->string('checked_at', 24)->nullable(); // both sides last read
                $table->string('recheck_at', 24)->nullable();
                $table->string('failure', 32)->nullable(); // why the last reading gave nothing
                $table->unsignedInteger('failures')->default(0); // in a row
                $table->timestamps(3);

                $table->index(['local_source', 'local_type', 'local_id'], 'afina_reconciliations_local');
                $table->index(['provider', 'connection_id', 'recheck_at'], 'afina_reconciliations_recheck');
                $table->index(['provider', 'connection_id', 'checked_at'], 'afina_reconciliations_checked');
            });
        }

        if (!Schema::hasTable('afina_reconciliation_observations')) {
            Schema::create('afina_reconciliation_observations', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('reconciliation_id');
                $table->string('side', 16); // local, external
                $table->string('state', 16); // present, deleted
                $table->longText('content'); // JSON: normalized values, hidden ones as keyed fingerprints
                $table->string('content_hash', 80);
                $table->text('evidence')->nullable(); // JSON, of a deletion
                $table->string('source_revision', 191)->nullable();
                $table->string('observed_at', 24);
                $table->dateTime('created_at', 3)->nullable();

                $table->index(['reconciliation_id', 'id'], 'afina_reconciliation_observations_of');
            });
        }

        if (!Schema::hasTable('afina_reconciliation_baselines')) {
            Schema::create('afina_reconciliation_baselines', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('reconciliation_id');
                $table->string('origin', 16); // exported, imported, compared, decided
                $table->longText('local'); // JSON, like an observation
                $table->longText('external');
                $table->text('accepted')->nullable(); // JSON list: the fields a person accepted as different
                $table->dateTime('created_at', 3)->nullable();

                $table->index(['reconciliation_id', 'id'], 'afina_reconciliation_baselines_of');
            });
        }

        if (!Schema::hasTable('afina_reconciliation_log')) {
            Schema::create('afina_reconciliation_log', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('reconciliation_id');
                $table->unsignedInteger('revision');
                $table->string('event', 16); // compared, unreadable, writing, agreed, write_ended, decided
                $table->text('data')->nullable(); // JSON: ids of what it was about, never a value
                $table->string('actor', 191)->nullable();
                $table->string('reason', 500)->nullable();
                $table->dateTime('created_at', 3)->nullable();

                $table->unique(['reconciliation_id', 'revision'], 'afina_reconciliation_log_revision'); // one change, so one decision, per revision
            });
        }

        if (!Schema::hasTable('afina_reconciliation_reviews')) {
            Schema::create('afina_reconciliation_reviews', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('reconciliation_id');
                $table->string('code', 40);
                $table->text('findings'); // JSON
                $table->string('findings_hash', 80);
                $table->dateTime('opened_at', 3);
                $table->dateTime('closed_at', 3)->nullable();
                $table->string('action', 64)->nullable();
                $table->string('actor', 191)->nullable();
                $table->string('reason', 500)->nullable();

                $table->index(['closed_at', 'opened_at'], 'afina_reconciliation_reviews_open');
                $table->index(['reconciliation_id', 'closed_at'], 'afina_reconciliation_reviews_of');
            });
        }
    }

    public function down(): void
    {
        // Intentionally empty: accounting evidence is never dropped by a rollback.
    }
};
