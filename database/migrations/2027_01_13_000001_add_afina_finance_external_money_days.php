<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The days of an external money movement (ExternalMoneyLedger::redated()). `occurred_at` stays the day it was adopted
 * with; `reported_occurred_at` is the day the service showed last and `settled_occurred_at` the changed day a person
 * settled, both null while no other day was reported or settled. Existing rows need no filling. Each event keeps the
 * movement's day after it. The day Finance has of the payment, in afina_transactions, never follows them.
 *
 * The ledger looks at days only once all three columns exist. Every step is checked on its own, so a run that stopped
 * halfway continues.
 */
return new class extends Migration {
    /** In this order: the ledger takes the columns of the movements as a sign that the events have theirs. */
    private const COLUMNS = [
        ['afina_finance_external_money_events', 'occurred_at'],
        ['afina_finance_external_money', 'reported_occurred_at'],
        ['afina_finance_external_money', 'settled_occurred_at'],
    ];

    public function up(): void
    {
        foreach (self::COLUMNS as [$table, $column]) {
            if (Schema::hasTable($table) && !Schema::hasColumn($table, $column)) {
                Schema::table($table, static fn (Blueprint $t) => $t->dateTime($column, 3)->nullable());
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
