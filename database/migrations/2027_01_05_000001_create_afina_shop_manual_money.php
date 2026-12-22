<?php

use Elcreator\aFina\Database\IdentityCollation;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Money a person recorded in the shop by hand (SCommerce\Payments\ManualMoney): one row per row of the shop's payments
 * ledger, with what proves it. A paid status without a recorded receipt waits here for a decision and is no money until then.
 */
return new class extends Migration {
    public function up(): void
    {
        $driver = Schema::getConnection()->getDriverName();

        if (!Schema::hasTable('afina_shop_manual_money')) {
            Schema::create('afina_shop_manual_money', function (Blueprint $table) use ($driver) {
                $table->bigIncrements('id');
                $table->char('uuid', 36)->unique();
                $table->string('commerce_source', 64);
                $table->unsignedBigInteger('ledger_row_id'); // the shop's own row, the source of truth of the movement
                $table->string('environment', 8);
                $table->string('order_local_id', 64);
                $table->string('kind', 16); // receipt
                $table->string('basis', 16); // recorded: entered with its details; paid_flag: only a paid status
                $table->string('currency', 3);
                $table->bigInteger('amount_minor');
                $table->string('method_code', 64)->nullable();
                IdentityCollation::apply($table->string('transaction_ref', 191)->nullable(), $driver); // bank or terminal reference
                $table->date('paid_on')->nullable();
                $table->string('actor', 64)->nullable(); // who recorded it in the shop
                $table->string('state', 16); // held|captured|declined|withdrawn
                $table->string('code', 48)->nullable(); // of the open review
                $table->unsignedInteger('revision')->default(1);
                $table->dateTime('opened_at', 3)->nullable();
                $table->char('payment_uuid', 36)->nullable(); // the Finance payment uuid once it counts
                $table->string('decision', 16)->nullable();
                $table->string('decided_by', 64)->nullable();
                $table->text('reason')->nullable();
                $table->dateTime('decided_at', 3)->nullable();
                $table->timestamps(3);

                $table->unique(['commerce_source', 'ledger_row_id'], 'afina_shop_manual_money_row');
                $table->index(['environment', 'commerce_source', 'order_local_id'], 'afina_shop_manual_money_order');
                $table->index(['state', 'opened_at'], 'afina_shop_manual_money_open');
                $table->index(['transaction_ref'], 'afina_shop_manual_money_ref');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('afina_shop_manual_money');
    }
};
