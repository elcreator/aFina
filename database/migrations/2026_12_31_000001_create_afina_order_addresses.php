<?php

use Elcreator\aFina\Database\IdentityCollation;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The address rule (Addresses\AddressRule), one row, and the orders that wait until a person writes their address
 * (Addresses\AddressRequests). Idempotent, no foreign keys and a no-op down(), for the same reasons as the kernel
 * tables migration.
 */
return new class extends Migration {
    public function up(): void
    {
        $driver = DB::connection()->getDriverName();

        if (!Schema::hasTable('afina_order_address_rule')) {
            Schema::create('afina_order_address_rule', function (Blueprint $table) {
                $table->unsignedTinyInteger('id')->primary(); // always 1
                $table->timestamp('enforced_at', 3)->nullable(); // null: only warned about; set once, never cleared
                $table->string('enforced_by', 64)->nullable(); // install|document_issuers.rules|issuer:<provider>|an operator
                $table->string('reason', 500)->nullable(); // redacted
                $table->json('before')->nullable(); // what already issued documents at the update of a running site
                $table->timestamp('noted_at', 3)->nullable(); // an operator saw that aFina switched it on
                $table->timestamps(3);
            });
        }

        if (!Schema::hasTable('afina_order_addresses')) {
            Schema::create('afina_order_addresses', function (Blueprint $table) use ($driver) {
                $table->char('id', 36)->primary();
                $table->string('environment', 32);
                $table->string('source', 64);
                $table->string('local_type', 64);
                IdentityCollation::apply($table->string('local_id', 191), $driver);
                $table->string('state', 16); // open|done|dismissed
                $table->string('missing', 64); // names of the fields, never values
                $table->string('cause', 16); // order|payment|document
                $table->timestamp('asked_at', 3)->useCurrent();
                $table->string('closed_by', 64)->nullable();
                $table->string('reason', 500)->nullable(); // redacted
                $table->timestamp('closed_at', 3)->nullable();
                $table->timestamps(3);

                $table->unique(['environment', 'source', 'local_type', 'local_id'], 'afina_order_addresses_order');
                $table->index(['state', 'asked_at'], 'afina_order_addresses_open');
            });
        }
    }

    public function down(): void
    {
        // Intentionally empty: see the class comment.
    }
};
