<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * When an identifier was erased last, and when the order of an e-mail was placed: an erased buyer who orders again gets
 * the e-mails about the new order. Older rows have neither. Idempotent.
 */
return new class extends Migration {
    public function up(): void
    {
        // The ledger last: BuyerMails::installed() looks for its column.
        foreach (['afina_erasure_marks' => 'erased_ts', 'afina_buyer_mails' => 'ordered_ts'] as $table => $column) {
            Schema::hasColumn($table, $column) || Schema::table($table, static fn (Blueprint $t) => $t->bigInteger($column)->nullable());
        }
    }

    public function down(): void
    {
        // Intentionally empty: without the times nobody can tell a new order from an erased one.
    }
};
