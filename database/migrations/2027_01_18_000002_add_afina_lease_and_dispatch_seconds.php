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
 * The moments that decide whether a remote call may still be in flight, as whole seconds since 1970 UTC
 * (Support\EventTime), so a change of the website's time zone cannot end them early. The older columns stay as they are.
 *
 * Existing rows are read in the website's present zone. A time in the hour the clocks repeat in autumn has two moments:
 * its seconds stay NULL, the row is listed in the log, and readers take the safe one of the two.
 *
 * Every step is checked on its own and only empty seconds are filled, so a run that stopped halfway continues.
 */
return new class extends Migration {
    /** Table => older column => [seconds, where a fraction goes]. */
    private const COLUMNS = [
        'afina_operations' => [
            'created_at' => ['created_ts', EventTime::EARLIER],
            'last_dispatched_at' => ['last_dispatched_ts', EventTime::LATER],
            'lease_until' => ['lease_until_ts', EventTime::LATER],
        ],
        'afina_deliveries' => [
            'lease_until' => ['lease_until_ts', EventTime::LATER],
            'parked_at' => ['parked_ts', EventTime::LATER],
            'parked_until' => ['parked_until_ts', EventTime::LATER],
        ],
        'afina_jobs' => [
            'lease_until' => ['lease_until_ts', EventTime::LATER],
        ],
    ];

    public function up(): void
    {
        foreach (self::COLUMNS as $table => $columns) {
            if (!Schema::hasTable($table)) {
                continue;
            }

            foreach ($columns as [$seconds]) {
                if (!Schema::hasColumn($table, $seconds)) {
                    Schema::table($table, static fn (Blueprint $t) => $t->bigInteger($seconds)->nullable());
                }
            }

            $this->fill($table, $columns);
        }
    }

    public function down(): void
    {
        foreach (self::COLUMNS as $table => $columns) {
            foreach ($columns as [$seconds]) {
                if (Schema::hasTable($table) && Schema::hasColumn($table, $seconds)) {
                    Schema::table($table, static fn (Blueprint $t) => $t->dropColumn($seconds));
                }
            }
        }
    }

    /** @param array<string, array{0: string, 1: string}> $columns */
    private function fill(string $table, array $columns): void
    {
        $zone = SiteDay::zone();
        $query = DB::table($table)->select(['id', ...array_keys($columns), ...array_column($columns, 0)])
            ->where(static function ($q) use ($columns) {
                foreach ($columns as $older => [$seconds]) {
                    $q->orWhere(static fn ($q) => $q->whereNotNull($older)->whereNull($seconds));
                }
            });

        $query->chunkById(500, function ($rows) use ($table, $columns, $zone) {
            $unclear = [];

            DB::transaction(static function () use ($rows, $table, $columns, $zone, &$unclear) {
                foreach ($rows as $row) {
                    foreach ($columns as $older => [$seconds, $side]) {
                        if ($row->{$older} === null || $row->{$seconds} !== null) {
                            continue;
                        }

                        $moments = EventTime::moments((string) $row->{$older}, $zone);

                        if (count($moments) > 1) {
                            $unclear[$older][] = (string) $row->id;
                            continue;
                        }

                        // A worker may have written the row meanwhile.
                        DB::table($table)->where('id', $row->id)->where($older, $row->{$older})->whereNull($seconds)
                            ->update([$seconds => EventTime::seconds($moments[0], $side)]);
                    }
                }
            });

            foreach ($unclear as $older => $ids) {
                $this->logger()?->warning("aFina: {$table}.{$older} of these rows is in the hour the clocks repeat; its seconds stay empty.",
                    ['zone' => $zone, 'ids' => $ids]);
            }
        });
    }

    private function logger(): ?LoggerInterface
    {
        $app = Container::getInstance();

        return $app->bound(LoggerInterface::class) ? $app->make(LoggerInterface::class) : null;
    }
};
