<?php

use Elcreator\aFina\Database\IdentityCollation;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Money an accountant recorded in an accounting service before the shop knew of it (Finance\External): one row per
 * remote payment, credit or write-off and allocation, its linked events, and where each exported or adopted movement
 * came from. Only an adopted payment becomes money in afina_payments; credits and write-offs stay here.
 */
return new class extends Migration {
    public function up(): void
    {
        $driver = Schema::getConnection()->getDriverName();

        if (!Schema::hasTable('afina_finance_external_money')) {
            Schema::create('afina_finance_external_money', function (Blueprint $table) use ($driver) {
                $table->bigIncrements('id');
                $table->char('uuid', 36)->unique();
                $table->char('identity_key', 64)->unique(); // sha256 of environment, connection, organization, kind, remote id and allocation id
                $table->string('source', 32); // the internal payment source of the package, such as `zoho`
                $table->string('connection_id', 64);
                $table->string('environment', 8);
                IdentityCollation::apply($table->string('organization', 191), $driver); // '' when the service has none
                $table->string('kind', 16); // payment|credit|write_off
                IdentityCollation::apply($table->string('remote_id', 191), $driver);
                IdentityCollation::apply($table->string('allocation_id', 191), $driver)->default(''); // '' when the service has no allocation ids
                $table->string('basis', 16); // remote|evidence
                $table->string('evidence', 191)->nullable();
                $table->string('currency', 3);
                $table->bigInteger('amount_minor'); // as last seen
                $table->bigInteger('applied_minor')->default(0); // what counts for the order now; for a payment the capture in afina_payments
                $table->string('state', 16); // review|adopted|declined|own_export|reversed|deallocated
                $table->string('code', 48)->nullable(); // of the open review
                $table->unsignedInteger('revision')->default(0); // raised whenever the open review changes
                $table->text('candidates')->nullable(); // JSON of the targets the manager may choose
                $table->dateTime('opened_at', 3)->nullable();
                $table->string('commerce_source', 64)->nullable(); // the order it counts for, once adopted
                $table->string('order_local_type', 64)->nullable();
                $table->string('order_local_id', 64)->nullable();
                $table->char('payment_uuid', 36)->nullable(); // afina_payments.uuid of an adopted payment
                $table->string('method_code', 64)->default('');
                $table->string('ledger_kind', 16);
                $table->dateTime('occurred_at', 3)->nullable();
                $table->timestamps(3);

                $table->index(['environment', 'commerce_source', 'order_local_type', 'order_local_id'], 'afina_finance_external_money_order');
                $table->index(['state', 'opened_at'], 'afina_finance_external_money_open');
            });
        }

        if (!Schema::hasTable('afina_finance_external_money_events')) {
            Schema::create('afina_finance_external_money_events', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('money_id');
                $table->unsignedInteger('seq'); // 1, 2, ... per movement
                $table->unsignedBigInteger('follows_id')->nullable(); // the event this one changes
                $table->string('kind', 16); // adopted|declined|own_export|corrected|deallocated|reversed|restored|settled
                $table->bigInteger('amount_minor'); // the movement's amount after it
                $table->bigInteger('applied_delta_minor'); // what it changes in what counts for the order
                $table->string('evidence', 191)->nullable();
                $table->string('actor', 64)->nullable();
                $table->text('reason')->nullable();
                $table->dateTime('created_at', 3);

                $table->unique(['money_id', 'seq'], 'afina_finance_external_money_events_seq');
            });
        }

        if (!Schema::hasTable('afina_finance_external_origins')) {
            Schema::create('afina_finance_external_origins', function (Blueprint $table) use ($driver) {
                $table->bigIncrements('id');
                $table->string('environment', 8);
                $table->string('connection_id', 64);
                IdentityCollation::apply($table->string('organization', 191), $driver)->default(''); // the service's organization; '' when it has none
                $table->string('origin', 16); // afina: exported from here; external: adopted from the service
                $table->string('state', 16); // attempt|confirmed|failed
                $table->string('local_kind', 32); // payment, refund, ...
                IdentityCollation::apply($table->string('local_ref', 191), $driver); // such as afina_payments.uuid
                $table->string('remote_kind', 32);
                IdentityCollation::apply($table->string('remote_id', 191), $driver)->default(''); // '' while unknown
                $table->string('commerce_source', 64)->nullable();
                $table->string('order_local_type', 64)->nullable();
                $table->string('order_local_id', 64)->nullable();
                $table->string('currency', 3)->nullable();
                $table->bigInteger('amount_minor')->nullable();
                $table->timestamps(3);

                $table->unique(['environment', 'connection_id', 'origin', 'local_kind', 'local_ref'], 'afina_finance_external_origins_local');
                $table->index(['environment', 'connection_id', 'organization', 'remote_kind', 'remote_id'], 'afina_finance_external_origins_remote');
                $table->index(['local_kind', 'local_ref'], 'afina_finance_external_origins_ref');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('afina_finance_external_origins');
        Schema::dropIfExists('afina_finance_external_money_events');
        Schema::dropIfExists('afina_finance_external_money');
    }
};
