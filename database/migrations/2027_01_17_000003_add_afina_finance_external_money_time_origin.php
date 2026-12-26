<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Where the times of external money come from: `time` when the service told it, `day` when the service told only a day and
 * aFina made a time that stands for it (ExternalMoneyLedger::FROM_TIME, FROM_DAY). `occurred_from` is about `occurred_at`,
 * `reported_from` about `reported_occurred_at`; `settled_occurred_at` is a copy of the time shown last and has its origin.
 * Each event has the origin of its own time.
 *
 * Existing rows stay NULL, which is "not known": the time alone does not tell. No day and no time is changed, here or
 * in afina_transactions, whose times of adopted payments are copies that do not tell their origin.
 *
 * The ledger uses the columns only once all exist. Every step is checked on its own, so a run that stopped halfway
 * continues.
 */
return new class extends Migration {
    /** In this order: the ledger takes the columns of the movements as a sign that the events have theirs. */
    private const COLUMNS = [
        ['afina_finance_external_money_events', 'occurred_from'],
        ['afina_finance_external_money', 'occurred_from'],
        ['afina_finance_external_money', 'reported_from'],
    ];

    public function up(): void
    {
        foreach (self::COLUMNS as [$table, $column]) {
            if (Schema::hasTable($table) && !Schema::hasColumn($table, $column)) {
                Schema::table($table, static fn (Blueprint $t) => $t->string($column, 8)->nullable());
            }
        }
    }

    public function down(): void
    {
        foreach (array_reverse(self::COLUMNS) as [$table, $column]) {
            if (Schema::hasTable($table) && Schema::hasColumn($table, $column)) {
                Schema::table($table, static fn (Blueprint $t) => $t->dropColumn($column));
            }
        }
    }
};
