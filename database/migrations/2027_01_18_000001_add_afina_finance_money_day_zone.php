<?php

use Elcreator\aFina\Support\EventTime;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The time zone a payment or refund was recorded in (Support\EventTime): `day_zone`, an IANA name, and `day_zone_from`,
 * `recorded` or `assumed`. No time and no day is changed: `occurred_at` of afina_transactions is UTC and stays so.
 *
 * Existing rows: a payment adopted from an accounting service gets the zone kept with its movement, or UTC (`assumed`) when
 * the movement has none, as its day was counted in UTC. Every other row gets the website's present zone, `assumed`.
 *
 * Every step is checked on its own and only rows without a zone are filled, so a run that stopped halfway continues.
 */
return new class extends Migration {
    private const LEDGER = 'afina_transactions';
    private const TABLES = [self::LEDGER, 'afina_shop_manual_money'];
    private const MOVEMENTS = 'afina_finance_external_money';
    private const COLUMNS = ['day_zone' => 64, 'day_zone_from' => 8];

    public function up(): void
    {
        foreach (self::TABLES as $table) {
            if (!Schema::hasTable($table)) {
                continue;
            }

            foreach (self::COLUMNS as $column => $length) {
                if (!Schema::hasColumn($table, $column)) {
                    Schema::table($table, static fn (Blueprint $t) => $t->string($column, $length)->nullable());
                }
            }

            // Before the website's zone fills the rest.
            if ($table === self::LEDGER) {
                $this->adopted();
            }

            $assumed = EventTime::zone(null, EventTime::ASSUMED);
            DB::table($table)->select('id')->whereNull('day_zone')->chunkById(1000, static function ($rows) use ($table, $assumed) {
                DB::table($table)->whereIn('id', $rows->pluck('id')->all())->whereNull('day_zone')->update($assumed);
            });
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $table) {
            foreach (array_reverse(array_keys(self::COLUMNS)) as $column) {
                if (Schema::hasTable($table) && Schema::hasColumn($table, $column)) {
                    Schema::table($table, static fn (Blueprint $t) => $t->dropColumn($column));
                }
            }
        }
    }

    /** Captures that ExternalMoneyLedger made: caused by `external:<uuid of the movement>`. */
    private function adopted(): void
    {
        if (!Schema::hasTable(self::MOVEMENTS) || !Schema::hasColumn(self::MOVEMENTS, 'day_zone')) {
            return;
        }

        DB::table(self::LEDGER)->select(['id', 'causation_id'])->whereNull('day_zone')->where('type', 'capture')->where('causation_id', 'like', 'external:%')
            ->chunkById(500, static function ($rows) {
                $movements = $rows->mapWithKeys(static fn (object $t) => [(int) $t->id => substr((string) $t->causation_id, strlen('external:'))]);
                $zones = DB::table(self::MOVEMENTS)->whereIn('uuid', $movements->unique()->values()->all())->pluck('day_zone', 'uuid')->all();

                foreach ($movements as $id => $uuid) {
                    if (array_key_exists($uuid, $zones)) {
                        DB::table(self::LEDGER)->where('id', $id)->whereNull('day_zone')
                            ->update($zones[$uuid] === null ? EventTime::zone('UTC', EventTime::ASSUMED) : EventTime::zone((string) $zones[$uuid]));
                    }
                }
            });
    }
};
