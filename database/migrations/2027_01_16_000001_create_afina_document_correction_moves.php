<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What became of the settlements a withdrawn correction held: the part another correction took over, or a person released.
 * With it, the replacement a withdrawn correction was swapped for, the settlement a decision moved a part to, and the
 * refund a settlement outside aFina turned out to be. Existing rows keep NULL.
 * The table is created last: code that finds it relies on the columns too.
 * Idempotent, no foreign keys and a no-op down(), for the same reasons as the kernel tables migration.
 */
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('afina_document_corrections') && !Schema::hasColumn('afina_document_corrections', 'replaced_by_id')) {
            Schema::table('afina_document_corrections', static fn (Blueprint $t) => $t->unsignedBigInteger('replaced_by_id')->nullable());
        }

        if (Schema::hasTable('afina_document_correction_decisions') && !Schema::hasColumn('afina_document_correction_decisions', 'target_id')) {
            Schema::table('afina_document_correction_decisions', static fn (Blueprint $t) => $t->unsignedBigInteger('target_id')->nullable()); // move: the settlement of the correction that took the part over
        }

        if (Schema::hasTable('afina_document_correction_settlements') && !Schema::hasColumn('afina_document_correction_settlements', 'refund_uuid')) {
            Schema::table('afina_document_correction_settlements', static function (Blueprint $t) {
                $t->char('refund_uuid', 36)->nullable(); // external_refund: the aFina refund recorded later for the same money
                $t->bigInteger('refund_minor')->nullable(); // how much of the amount is that refund
                $t->string('refund_linked_by', 64)->nullable();
                $t->index(['refund_uuid'], 'afina_document_correction_settlements_refund');
            });
        }

        if (!Schema::hasTable('afina_document_correction_moves')) {
            Schema::create('afina_document_correction_moves', static function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('from_settlement_id');
                $table->unsignedBigInteger('to_settlement_id')->nullable(); // NULL: released, no correction holds it
                $table->bigInteger('amount_minor');
                $table->bigInteger('refund_minor')->default(0); // how much of it is the aFina refund the settlement names or was identified as
                $table->dateTime('created_at', 3);

                $table->index(['from_settlement_id'], 'afina_document_correction_moves_from');
            });
        }
    }

    public function down(): void
    {
        // Intentionally empty: see the class comment.
    }
};
