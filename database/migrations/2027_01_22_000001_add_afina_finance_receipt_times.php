<?php

use Elcreator\aFina\Support\EventTime;
use Illuminate\Container\Container;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Psr\Log\LoggerInterface;

/**
 * When a payment webhook receipt arrived, was quarantined, replayed and dismissed, as whole seconds since 1970 UTC, and
 * the time zone of the receipt (Support\EventTime). In the way of 2027_01_21_000001.
 */
return new class extends Migration {
    private const TABLE = 'afina_finance_webhook_receipts';
    private const SECONDS = ['received_at' => 'received_ts', 'quarantined_at' => 'quarantined_ts', 'replayed_at' => 'replayed_ts',
        'dismissed_at' => 'dismissed_ts'];
    private const ZONE = ['day_zone' => 64, 'day_zone_from' => 8];

    public function up(): void
    {
        if (!Schema::hasTable(self::TABLE)) {
            return;
        }

        foreach (self::SECONDS as $seconds) {
            if (!Schema::hasColumn(self::TABLE, $seconds)) {
                Schema::table(self::TABLE, static fn (Blueprint $t) => $t->bigInteger($seconds)->nullable());
            }
        }

        foreach (self::ZONE as $column => $length) {
            if (!Schema::hasColumn(self::TABLE, $column)) {
                Schema::table(self::TABLE, static fn (Blueprint $t) => $t->string($column, $length)->nullable());
            }
        }

        // First: a later run then reads the rest in the same zone, whatever the website's is by then.
        DB::table(self::TABLE)->whereNull('day_zone')->update(EventTime::zone(null, EventTime::ASSUMED));

        foreach (self::SECONDS as $older => $seconds) {
            // Receipts from before quarantine have no such column to read.
            if (!Schema::hasColumn(self::TABLE, $older)) {
                continue;
            }

            DB::table(self::TABLE)->select(['id', $older, 'day_zone'])->whereNotNull($older)->whereNull($seconds)
                ->chunkById(500, static function ($rows) use ($older, $seconds) {
                    $unclear = [];

                    foreach ($rows as $row) {
                        $moments = EventTime::moments((string) $row->{$older}, EventTime::zoneOf($row));

                        if (count($moments) > 1) {
                            $unclear[] = (int) $row->id;
                        } else {
                            DB::table(self::TABLE)->where('id', $row->id)->where($older, $row->{$older})->whereNull($seconds)
                                ->update([$seconds => EventTime::seconds($moments[0], EventTime::EARLIER)]);
                        }
                    }

                    self::unclear($older, $unclear);
                });
        }
    }

    public function down(): void
    {
        foreach ([...array_values(self::SECONDS), ...array_keys(self::ZONE)] as $column) {
            if (Schema::hasTable(self::TABLE) && Schema::hasColumn(self::TABLE, $column)) {
                Schema::table(self::TABLE, static fn (Blueprint $t) => $t->dropColumn($column));
            }
        }
    }

    /** @param list<int> $ids */
    private static function unclear(string $column, array $ids): void
    {
        $app = Container::getInstance();

        if ($ids !== [] && $app->bound(LoggerInterface::class)) {
            $app->make(LoggerInterface::class)->warning('aFina: ' . self::TABLE . ".{$column} of these rows is in the hour the clocks repeat; its seconds stay empty.",
                ['ids' => $ids]);
        }
    }
};
