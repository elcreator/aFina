<?php

use Elcreator\aFina\Database\IdentityCollation;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Accounting periods and the postings checked against them (Periods\PeriodRegistry, Periods\PostingRegistry): the
 * ledgers, what their systems reported (a new answer is a new row), the postings with an append-only log, and the
 * reviews with the operator's decisions.
 *
 * Re-runnable: each table is created only when missing. No foreign keys, and a no-op down(): this is accounting
 * evidence, like the legal documents.
 */
return new class extends Migration {
    public function up(): void
    {
        $driver = Schema::getConnection()->getDriverName();

        if (!Schema::hasTable('afina_period_ledgers')) {
            Schema::create('afina_period_ledgers', function (Blueprint $table) use ($driver) {
                $table->bigIncrements('id');
                $table->string('provider', 64);
                $table->string('connection_id', 64)->default('');
                $table->string('environment', 16);
                IdentityCollation::apply($table->string('entity', 64)->default(''), $driver);
                $table->string('ledger', 32);
                $table->unsignedBigInteger('report_id')->nullable(); // the report in effect
                $table->timestamps(3);

                $table->unique(['provider', 'connection_id', 'environment', 'entity', 'ledger'], 'afina_period_ledgers_identity');
            });
        }

        if (!Schema::hasTable('afina_period_reports')) {
            Schema::create('afina_period_reports', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('ledger_id');
                $table->text('periods'); // JSON list of state, from, until
                $table->string('time_zone', 64);
                $table->string('source', 191);
                $table->string('first_at', 24); // RFC 3339 UTC, when the system first answered this
                $table->string('checked_at', 24); // and when it last did
                $table->dateTime('created_at', 3)->nullable();

                $table->index(['ledger_id', 'id'], 'afina_period_reports_ledger');
            });
        }

        if (!Schema::hasTable('afina_postings')) {
            Schema::create('afina_postings', function (Blueprint $table) use ($driver) {
                $table->bigIncrements('id');
                $table->char('uuid', 36)->unique();
                $table->unsignedBigInteger('ledger_id');
                IdentityCollation::apply($table->string('event_key', 191), $driver);
                $table->string('purpose', 32);
                $table->string('status', 16); // ready, waiting, sending, posted, external
                $table->unsignedInteger('attempt')->default(1); // part of the idempotency key
                $table->text('dates'); // JSON: the source's dates, only ever added to
                $table->text('required'); // JSON list of date kinds
                $table->boolean('refuses_locked')->default(false);
                $table->boolean('adjustable')->default(false);
                $table->text('deadlines')->nullable(); // JSON list
                $table->text('orders')->nullable(); // JSON list of subjects, woken by a decision
                $table->string('document_id', 36)->nullable();
                $table->text('period')->nullable(); // JSON: the answer it was last checked against
                $table->string('route', 16)->nullable(); // the decision in effect
                $table->text('route_date')->nullable(); // JSON: the day a person chose
                $table->string('actor', 191)->nullable();
                $table->string('reason', 500)->nullable();
                $table->string('evidence', 500)->nullable();
                $table->string('reference', 191)->nullable(); // of the entry in the accounting system
                $table->string('rejection', 500)->nullable();
                $table->string('rejected_date', 10)->nullable();
                $table->string('rejected_at', 24)->nullable();
                $table->boolean('rejection_open')->default(false); // no decision followed yet
                $table->string('review_code', 40)->nullable(); // of the open review
                $table->timestamps(3);

                $table->unique(['ledger_id', 'event_key'], 'afina_postings_event');
                $table->index(['ledger_id', 'status'], 'afina_postings_status');
                $table->index(['ledger_id', 'rejected_date', 'rejected_at'], 'afina_postings_rejected');
                $table->index(['document_id'], 'afina_postings_document');
            });
        }

        if (!Schema::hasTable('afina_posting_log')) {
            Schema::create('afina_posting_log', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('posting_id');
                $table->string('event', 16); // planned, dates_added, decided, sending, rejected, not_posted, posted
                $table->unsignedInteger('attempt');
                $table->text('data')->nullable(); // JSON
                $table->string('actor', 191)->nullable();
                $table->string('reason', 500)->nullable();
                $table->dateTime('created_at', 3)->nullable();

                $table->index(['posting_id', 'id'], 'afina_posting_log_posting');
            });
        }

        if (!Schema::hasTable('afina_posting_reviews')) {
            Schema::create('afina_posting_reviews', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('posting_id');
                $table->string('code', 40);
                $table->text('findings'); // JSON
                $table->string('findings_hash', 80);
                $table->dateTime('opened_at', 3);
                $table->dateTime('closed_at', 3)->nullable();
                $table->string('action', 32)->nullable();
                $table->string('actor', 191)->nullable();
                $table->string('reason', 500)->nullable();

                $table->index(['closed_at', 'opened_at'], 'afina_posting_reviews_open');
                $table->index(['posting_id', 'closed_at'], 'afina_posting_reviews_posting');
            });
        }
    }

    public function down(): void
    {
        // Intentionally empty: accounting evidence is never dropped by a rollback.
    }
};
