<?php

use Elcreator\aFina\Support\EventTime;
use Elcreator\aFina\Support\SiteDay;
use Illuminate\Container\Container;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Psr\Log\LoggerInterface;

/**
 * When a review was opened, an agent decided and a step of a posting was logged, as whole seconds since 1970 UTC
 * (Support\EventTime); the decision and the log keep their time zone too. In the way of 2027_01_22_000001.
 */
return new class extends Migration {
    /** table => [older column in local time, its seconds, whether the row keeps the zone of this event] */
    private const TABLES = [
        'afina_posting_reviews' => ['opened_at', 'opened_ts', false],
        'afina_settlement_reviews' => ['opened_at', 'opened_ts', false],
        // Its day_zone is the zone of the money movement, not of the review.
        'afina_finance_external_money' => ['opened_at', 'opened_ts', false],
        'afina_posting_decisions' => ['decided_at', 'decided_ts', true],
        'afina_posting_log' => ['created_at', 'created_ts', true],
    ];
    private const ZONE = ['day_zone' => 64, 'day_zone_from' => 8];

    public function up(): void
    {
        foreach (self::TABLES as $table => [$older, $seconds, $zoned]) {
            if (!Schema::hasTable($table)) {
                continue;
            }

            if (!Schema::hasColumn($table, $seconds)) {
                Schema::table($table, static fn (Blueprint $t) => $t->bigInteger($seconds)->nullable());
            }

            if ($zoned) {
                foreach (self::ZONE as $column => $length) {
                    if (!Schema::hasColumn($table, $column)) {
                        Schema::table($table, static fn (Blueprint $t) => $t->string($column, $length)->nullable());
                    }
                }

                // First: a later run then reads the rest in the same zone, whatever the website's is by then.
                DB::table($table)->whereNull('day_zone')->update(EventTime::zone(null, EventTime::ASSUMED));
            }

            $this->fill($table, $older, $seconds, $zoned);
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $table => [, $seconds, $zoned]) {
            foreach ([$seconds, ...($zoned ? array_keys(self::ZONE) : [])] as $column) {
                if (Schema::hasTable($table) && Schema::hasColumn($table, $column)) {
                    Schema::table($table, static fn (Blueprint $t) => $t->dropColumn($column));
                }
            }
        }
    }

    private function fill(string $table, string $older, string $seconds, bool $zoned): void
    {
        DB::table($table)->select(['id', $older, ...($zoned ? ['day_zone'] : [])])->whereNotNull($older)->whereNull($seconds)
            ->chunkById(500, static function ($rows) use ($table, $older, $seconds, $zoned) {
                $unclear = [];

                foreach ($rows as $row) {
                    $moments = EventTime::moments((string) $row->{$older}, $zoned ? EventTime::zoneOf($row) : SiteDay::zone());

                    if (count($moments) > 1) {
                        $unclear[] = (int) $row->id;
                    } else {
                        DB::table($table)->where('id', $row->id)->where($older, $row->{$older})->whereNull($seconds)
                            ->update([$seconds => EventTime::seconds($moments[0], EventTime::EARLIER)]);
                    }
                }

                $app = Container::getInstance();

                if ($unclear !== [] && $app->bound(LoggerInterface::class)) {
                    $app->make(LoggerInterface::class)->warning("aFina: {$table}.{$older} of these rows is in the hour the clocks repeat; its seconds stay empty.",
                        ['ids' => $unclear]);
                }
            });
    }
};
