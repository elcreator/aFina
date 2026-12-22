<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The orders and amounts of one local payment (afina_payments) that aFina exports to several invoices (ExternalOrigins::exporting() with a list),
 * so a movement of the service is held for each while the outcome is open. An export of one allocation keeps it on its
 * origin row only, as before.
 */
return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('afina_finance_external_origin_allocations')) {
            Schema::create('afina_finance_external_origin_allocations', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('origin_id'); // afina_finance_external_origins.id
                $table->unsignedSmallInteger('seq'); // its place in the list: two equal allocations stay two
                $table->string('commerce_source', 64);
                $table->string('order_local_type', 64);
                $table->string('order_local_id', 64);
                $table->string('currency', 3);
                $table->bigInteger('amount_minor');
                $table->dateTime('created_at', 3);

                $table->unique(['origin_id', 'seq'], 'afina_fin_ext_origin_alloc_seq');
                $table->index(['commerce_source', 'order_local_type', 'order_local_id'], 'afina_fin_ext_origin_alloc_order');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('afina_finance_external_origin_allocations');
    }
};
