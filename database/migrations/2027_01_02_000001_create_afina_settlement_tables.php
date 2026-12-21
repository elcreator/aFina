<?php

use Elcreator\aFina\Database\IdentityCollation;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Provider settlements (Settlement\SettlementLedger): the movements of an account's balance with their revisions
 * (append-only), which movements each reading listed, the periods that were read, each reading of them with the balances told (append-only), and the reviews
 * opened for them with the operator's decisions.
 *
 * Re-runnable: each table is created only when missing. No foreign keys, and a no-op down(): this is accounting evidence.
 */
return new class extends Migration {
    public function up(): void
    {
        $driver = Schema::getConnection()->getDriverName();
        $scope = static function (Blueprint $table) use ($driver): void {
            // Provider and environment are lowercase by contract; connection ids differing by case are different scopes.
            $table->string('provider', 64);
            IdentityCollation::apply($table->string('connection_id', 64)->default(''), $driver);
            $table->string('environment', 16);
            IdentityCollation::apply($table->string('account', 64)->default(''), $driver);
        };

        if (!Schema::hasTable('afina_settlement_entries')) {
            Schema::create('afina_settlement_entries', function (Blueprint $table) use ($driver, $scope) {
                $table->bigIncrements('id');
                $table->char('uuid', 36)->unique();
                $scope($table);
                IdentityCollation::apply($table->string('source_id', 191), $driver);
                $table->unsignedInteger('current_revision')->nullable();
                // Of the current revision, to add up by. Null amounts are unknown.
                $table->string('kind', 32)->nullable();
                $table->string('balance', 32)->nullable();
                $table->string('currency', 3)->nullable();
                $table->string('posted_at', 24)->nullable(); // RFC 3339 UTC
                $table->bigInteger('amount_minor')->nullable();
                $table->bigInteger('fee_minor')->nullable(); // less what was given back
                $table->bigInteger('net_minor')->nullable(); // by how much it moved the balance
                $table->bigInteger('gap_minor')->nullable(); // the net told less the calculated one
                IdentityCollation::apply($table->string('payout_id', 191)->nullable(), $driver); // '' for none yet
                $table->boolean('itemized')->nullable();
                IdentityCollation::apply($table->string('transfer_id', 191)->nullable(), $driver);
                IdentityCollation::apply($table->string('reverses', 191)->nullable(), $driver);
                $table->unsignedInteger('corrected_revision')->nullable(); // the newest that contradicted what was known
                $table->boolean('withdrawn')->default(false);
                $table->string('seen_as_of', 24)->nullable(); // the newest report that had it
                $table->timestamps(3);

                $table->unique(['provider', 'connection_id', 'environment', 'account', 'source_id'], 'afina_settlement_entries_source');
                $table->index(['provider', 'connection_id', 'posted_at'], 'afina_settlement_entries_posted');
                $table->index(['payout_id'], 'afina_settlement_entries_payout');
                $table->index(['transfer_id'], 'afina_settlement_entries_transfer');
            });
        }

        if (!Schema::hasTable('afina_settlement_revisions')) {
            Schema::create('afina_settlement_revisions', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('entry_id');
                $table->unsignedInteger('revision');
                $table->string('origin', 16); // reported, corrected, late (evidence only), withdrawn
                $table->text('data'); // JSON: what is known with this revision; of a late one, what it said
                $table->string('data_hash', 80);
                $table->string('as_of', 24); // RFC 3339 UTC, the provider's time of the report
                $table->unsignedBigInteger('import_id')->nullable();
                $table->string('actor', 191)->nullable();
                $table->string('reason', 500)->nullable();
                $table->dateTime('created_at', 3)->nullable();

                $table->unique(['entry_id', 'revision'], 'afina_settlement_revisions_revision');
            });
        }

        if (!Schema::hasTable('afina_settlement_sightings')) {
            // Which movements each reading listed, whatever period they were posted in. Append-only.
            Schema::create('afina_settlement_sightings', function (Blueprint $table) {
                $table->unsignedBigInteger('entry_id');
                $table->unsignedBigInteger('import_id');
                $table->string('as_of', 24); // of the page that listed it first

                $table->unique(['import_id', 'entry_id'], 'afina_settlement_sightings_import');
                $table->index(['entry_id', 'as_of'], 'afina_settlement_sightings_entry');
            });
        }

        if (!Schema::hasTable('afina_settlement_periods')) {
            Schema::create('afina_settlement_periods', function (Blueprint $table) use ($scope) {
                $table->bigIncrements('id');
                $table->char('uuid', 36)->unique();
                $scope($table);
                $table->string('period_from', 24);
                $table->string('period_to', 24);
                $table->boolean('dirty')->default(false); // something in it changed since it was last checked
                $table->dateTime('created_at', 3)->nullable();

                $table->unique(['provider', 'connection_id', 'environment', 'account', 'period_from', 'period_to'], 'afina_settlement_periods_period');
            });
        }

        if (!Schema::hasTable('afina_settlement_imports')) {
            Schema::create('afina_settlement_imports', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('period_id');
                $table->string('status', 16); // running, complete, partial
                $table->string('problem', 32)->nullable(); // why it is partial
                $table->string('as_of', 24)->nullable(); // the oldest of its pages
                $table->unsignedInteger('pages')->default(0);
                $table->text('balances')->nullable(); // JSON list: balance, currency, opening and closing, those unknown left out
                $table->dateTime('started_at', 3);
                $table->dateTime('finished_at', 3)->nullable();

                $table->index(['period_id', 'status', 'as_of'], 'afina_settlement_imports_period');
            });
        }

        if (!Schema::hasTable('afina_settlement_reviews')) {
            Schema::create('afina_settlement_reviews', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('period_id');
                $table->string('balance', 32);
                $table->string('currency', 3);
                $table->string('code', 40); // of its first finding
                $table->text('findings'); // JSON: code => numbers and their hash
                $table->string('findings_hash', 80);
                $table->dateTime('opened_at', 3);
                $table->dateTime('closed_at', 3)->nullable();
                $table->string('action', 32)->nullable();
                $table->string('actor', 191)->nullable();
                $table->string('reason', 500)->nullable();

                $table->index(['closed_at', 'opened_at'], 'afina_settlement_reviews_open');
                $table->index(['period_id', 'closed_at'], 'afina_settlement_reviews_period');
            });
        }
    }

    public function down(): void
    {
        // Intentionally empty: accounting evidence is never dropped by a rollback.
    }
};
