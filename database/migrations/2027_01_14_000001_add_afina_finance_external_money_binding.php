<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The invoice an external money movement was adopted through (ExternalMoneyLedger::unbound()).
 *
 * - `bound_through`: the reference that bound the invoice to the order, as JSON [provider, entity type, external id];
 *   '' when the order was not bound to it. Null means unknown: existing rows stay null.
 * - `unbound_from`: JSON list of the invoices unlinked from the order since, oldest first; null while none is. One a
 *   person kept the money for has a fourth element, 'kept'.
 * - `waiting_code`: the review the one about the unlinked invoice stands in front of; it opens again after that.
 *
 * An adopted payment itself stays in afina_payments as it is; only a person's decision refunds it.
 *
 * The ledger uses them only once all three exist. Every step is checked on its own, so a run that stopped halfway
 * continues.
 */
return new class extends Migration {
    private const TABLE = 'afina_finance_external_money';

    public function up(): void
    {
        $columns = [
            'bound_through' => static fn (Blueprint $t) => $t->text('bound_through')->nullable(),
            'unbound_from' => static fn (Blueprint $t) => $t->text('unbound_from')->nullable(),
            'waiting_code' => static fn (Blueprint $t) => $t->string('waiting_code', 48)->nullable(),
        ];

        foreach ($columns as $column => $add) {
            if (Schema::hasTable(self::TABLE) && !Schema::hasColumn(self::TABLE, $column)) {
                Schema::table(self::TABLE, $add);
            }
        }
    }

    public function down(): void
    {
        foreach (['waiting_code', 'unbound_from', 'bound_through'] as $column) {
            if (Schema::hasTable(self::TABLE) && Schema::hasColumn(self::TABLE, $column)) {
                Schema::table(self::TABLE, static fn (Blueprint $t) => $t->dropColumn($column));
            }
        }
    }
};
