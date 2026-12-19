<?php

use Elcreator\aFina\Database\IdentityCollation;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Which service issues the documents of an order (Documents\Issuers\DocumentIssuers): one row per order, the
 * deliveries other services ended because of it, and the operator decisions about it, append-only. Existing orders get their row at their first question, so nothing is
 * filled here. Idempotent, no foreign keys and a no-op down(), for the same reasons as the kernel tables migration.
 */
return new class extends Migration {
    public function up(): void
    {
        $driver = DB::connection()->getDriverName();

        if (!Schema::hasTable('afina_document_issuers')) {
            Schema::create('afina_document_issuers', function (Blueprint $table) use ($driver) {
                $table->char('id', 36)->primary();
                $table->string('environment', 32);
                $table->string('source', 64);
                $table->string('local_type', 64);
                IdentityCollation::apply($table->string('local_id', 191), $driver);
                $table->string('state', 16); // assigned|unresolved|conflict
                $table->string('provider', 64)->default(''); // the owner when assigned; `nobody` when an operator said so
                $table->string('connection_id', 36)->default('');
                $table->string('rule', 64)->default(''); // only|rule:N|required|document|operator
                $table->string('country', 2)->nullable(); // the buyer's country the decision saw
                $table->string('code', 64)->nullable(); // why it is not assigned
                $table->string('reason', 500)->nullable(); // why not, or the duty behind `required`
                $table->json('providers')->nullable(); // who holds documents, for a conflict
                $table->string('assigned_by', 64)->nullable();
                $table->timestamp('assigned_at', 3)->nullable();
                $table->timestamp('claimed_at', 3)->nullable(); // the owner's last claim, right before a write to its service
                $table->timestamps(3);

                $table->unique(['environment', 'source', 'local_type', 'local_id'], 'afina_document_issuers_order');
                $table->index(['state', 'created_at'], 'afina_document_issuers_open');
            });
        }

        // Deliveries that were told the order is another service's: a reassignment runs them again.
        if (!Schema::hasTable('afina_document_issuer_skips')) {
            Schema::create('afina_document_issuer_skips', function (Blueprint $table) {
                $table->char('issuer_id', 36);
                $table->char('delivery_id', 36);

                $table->primary(['issuer_id', 'delivery_id']);
            });
        }

        if (!Schema::hasTable('afina_document_issuer_actions')) {
            Schema::create('afina_document_issuer_actions', function (Blueprint $table) {
                $table->char('id', 36)->primary();
                $table->char('issuer_id', 36);
                $table->string('from_state', 16);
                $table->string('from_provider', 64)->default('');
                $table->string('to_provider', 64);
                $table->string('actor_id', 64);
                $table->string('reason', 500)->nullable(); // redacted
                $table->timestamp('created_at', 3)->nullable();

                $table->index('issuer_id');
            });
        }
    }

    public function down(): void
    {
        // Intentionally empty: see the class comment.
    }
};
