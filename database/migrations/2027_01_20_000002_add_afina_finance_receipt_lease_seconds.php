<?php

use Elcreator\aFina\Support\EventTime;
use Elcreator\aFina\Support\SiteDay;
use Illuminate\Container\Container;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Psr\Log\LoggerInterface;

/** The lease of a finance webhook receipt as whole seconds since 1970 UTC, in the way of 2027_01_20_000001. */
return new class extends Migration {
    private const TABLE = 'afina_finance_webhook_receipts';

    public function up(): void
    {
        if (!Schema::hasTable(self::TABLE)) {
            return;
        }

        if (!Schema::hasColumn(self::TABLE, 'lease_until_ts')) {
            Schema::table(self::TABLE, static fn (Blueprint $t) => $t->bigInteger('lease_until_ts')->nullable());
        }

        $zone = SiteDay::zone();
        DB::table(self::TABLE)->select(['id', 'lease_until'])->whereNotNull('lease_until')->whereNull('lease_until_ts')
            ->chunkById(500, static function ($rows) use ($zone) {
                $unclear = [];

                foreach ($rows as $row) {
                    $moments = EventTime::moments((string) $row->lease_until, $zone);

                    if (count($moments) > 1) {
                        $unclear[] = (string) $row->id;
                    } else {
                        // A worker may have written the row meanwhile.
                        DB::table(self::TABLE)->where('id', $row->id)->where('lease_until', $row->lease_until)->whereNull('lease_until_ts')
                            ->update(['lease_until_ts' => EventTime::seconds($moments[0], EventTime::LATER)]);
                    }
                }

                self::unclear(self::TABLE . '.lease_until', $zone, $unclear);
            });
    }

    public function down(): void
    {
        if (Schema::hasTable(self::TABLE) && Schema::hasColumn(self::TABLE, 'lease_until_ts')) {
            Schema::table(self::TABLE, static fn (Blueprint $t) => $t->dropColumn('lease_until_ts'));
        }
    }

    /** @param list<string> $ids */
    private static function unclear(string $column, string $zone, array $ids): void
    {
        $app = Container::getInstance();

        if ($ids !== [] && $app->bound(LoggerInterface::class)) {
            $app->make(LoggerInterface::class)->warning("aFina: {$column} of these rows is in the hour the clocks repeat; its seconds stay empty.",
                ['zone' => $zone, 'ids' => $ids]);
        }
    }
};
