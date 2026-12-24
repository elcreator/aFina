<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The calendar days of an external money movement (ExternalMoneyLedger::dayOf()), each beside its time: `occurred_on`,
 * `reported_on` and `settled_on`, as Y-m-d. `day_zone` is the time zone they were taken in: the website's when the
 * movement was recorded. A later change of the website's time zone leaves them as they are.
 *
 * Existing rows need no filling: without a zone and a day, the day is the UTC one of the time, as it was compared before.
 *
 * The times of the payments in afina_transactions stay as they are.
 *
 * The ledger uses the columns only once all exist. Every step is checked on its own, so a run that stopped halfway
 * continues.
 */
return new class extends Migration {
    private const TABLE = 'afina_finance_external_money';
    private const COLUMNS = ['occurred_on' => 10, 'reported_on' => 10, 'settled_on' => 10, 'day_zone' => 64];

    public function up(): void
    {
        foreach (self::COLUMNS as $column => $length) {
            if (Schema::hasTable(self::TABLE) && !Schema::hasColumn(self::TABLE, $column)) {
                Schema::table(self::TABLE, static fn (Blueprint $t) => $t->string($column, $length)->nullable());
            }
        }
    }

    public function down(): void
    {
        foreach (array_reverse(array_keys(self::COLUMNS)) as $column) {
            if (Schema::hasTable(self::TABLE) && Schema::hasColumn(self::TABLE, $column)) {
                Schema::table(self::TABLE, static fn (Blueprint $t) => $t->dropColumn($column));
            }
        }
    }
};
