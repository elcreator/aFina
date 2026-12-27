<?php

use Elcreator\aFina\Settlement\SettlementRequest;
use Elcreator\aFina\Support\EventTime;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** The time zone a settlement period's boundaries are days of. Earlier periods get a guess, marked `assumed`. */
return new class extends Migration {
    private const TABLE = 'afina_settlement_periods';
    private const ZONE = ['day_zone' => 64, 'day_zone_from' => 8];

    public function up(): void
    {
        if (!Schema::hasTable(self::TABLE)) {
            return;
        }

        foreach (self::ZONE as $column => $length) {
            if (!Schema::hasColumn(self::TABLE, $column)) {
                Schema::table(self::TABLE, static fn (Blueprint $t) => $t->string($column, $length)->nullable());
            }
        }

        DB::table(self::TABLE)->select(['id', 'period_from'])->whereNull('day_zone')->chunkById(500, static function ($rows) {
            foreach ($rows as $row) {
                DB::table(self::TABLE)->where('id', $row->id)
                    ->update(EventTime::zone(SettlementRequest::dayZone(null, (string) $row->period_from), EventTime::ASSUMED));
            }
        });
    }

    public function down(): void
    {
        foreach (array_keys(self::ZONE) as $column) {
            if (Schema::hasTable(self::TABLE) && Schema::hasColumn(self::TABLE, $column)) {
                Schema::table(self::TABLE, static fn (Blueprint $t) => $t->dropColumn($column));
            }
        }
    }
};
