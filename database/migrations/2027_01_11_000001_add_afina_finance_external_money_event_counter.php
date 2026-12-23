<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The last event of each external money movement, kept on the movement's row (ExternalMoneyLedger::event()): the next
 * event takes its number from the locked row instead of reading the events, whose locking read of an empty range takes
 * a gap lock on InnoDB. Existing rows get the number and id of their last event. Events of adopted payments, whose money
 * is in afina_payments, are counted like any other.
 *
 * A null number means not counted yet: the ledger then numbers from the last event and fills the row itself, so events
 * written while this runs keep their numbers. The ledger writes 0 into the rows it inserts once both columns exist, and
 * this run fills a row only while it is still null, so it never overwrites a number a writer kept meanwhile. Every
 * worker must run that ledger before this runs: an older one writes events without the counter.
 *
 * Every step is checked on its own, so a run that stopped halfway continues.
 */
return new class extends Migration {
    private const TABLE = 'afina_finance_external_money';
    private const EVENTS = 'afina_finance_external_money_events';

    public function up(): void
    {
        if (!Schema::hasTable(self::TABLE)) {
            return;
        }

        foreach ([
            'last_event_seq' => static fn (Blueprint $t) => $t->unsignedInteger('last_event_seq')->nullable(),
            'last_event_id' => static fn (Blueprint $t) => $t->unsignedBigInteger('last_event_id')->nullable(),
        ] as $column => $add) {
            if (!Schema::hasColumn(self::TABLE, $column)) {
                Schema::table(self::TABLE, $add);
            }
        }

        if (!Schema::hasTable(self::EVENTS)) {
            return;
        }

        DB::table(self::TABLE)->whereNull('last_event_seq')->chunkById(500, static function ($rows): void {
            foreach ($rows as $row) {
                $last = DB::table(self::EVENTS)->where('money_id', $row->id)->orderByDesc('seq')->first(['id', 'seq']);
                // Still null: a writer that numbered an event meanwhile kept a newer number, which this read may miss.
                DB::table(self::TABLE)->where('id', $row->id)->whereNull('last_event_seq')
                    ->update(['last_event_seq' => (int) ($last?->seq ?? 0), 'last_event_id' => $last === null ? null : (int) $last->id]);
            }
        }, 'id');
    }

    public function down(): void
    {
        if (!Schema::hasTable(self::TABLE)) {
            return;
        }

        foreach (['last_event_id', 'last_event_seq'] as $column) {
            if (Schema::hasColumn(self::TABLE, $column)) {
                Schema::table(self::TABLE, static fn (Blueprint $t) => $t->dropColumn($column));
            }
        }
    }
};
