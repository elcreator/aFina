<?php

use Elcreator\aFina\Support\EventTime;
use Elcreator\aFina\Support\SiteDay;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The claim of a document service on an order and the leases of finance webhook receipts and poll checkpoints, as whole
 * seconds since 1970 UTC (Support\EventTime), so a change of the website's time zone cannot end them early.
 *
 * Existing rows are read in the website's present zone. In the hour the clocks repeat in autumn the seconds stay NULL and
 * readers take the later moment. Only empty seconds are filled, so a run that stopped halfway continues.
 */
return new class extends Migration {
    /** Table => [older column, seconds]. */
    private const COLUMNS = [
        'afina_document_issuers' => ['claimed_at', 'claimed_ts'],
        'afina_finance_webhook_receipts' => ['lease_until', 'lease_until_ts'],
        'afina_checkpoints' => ['lease_until', 'lease_until_ts'],
    ];

    public function up(): void
    {
        $zone = SiteDay::zone();

        foreach (self::COLUMNS as $table => [$older, $seconds]) {
            if (!Schema::hasTable($table)) {
                continue;
            }

            if (!Schema::hasColumn($table, $seconds)) {
                Schema::table($table, static fn (Blueprint $t) => $t->bigInteger($seconds)->nullable());
            }

            DB::table($table)->select(['id', $older])->whereNotNull($older)->whereNull($seconds)
                ->chunkById(500, static function ($rows) use ($table, $older, $seconds, $zone) {
                    foreach ($rows as $row) {
                        $moments = EventTime::moments((string) $row->{$older}, $zone);

                        if (count($moments) === 1) {
                            // A worker may have written the row meanwhile.
                            DB::table($table)->where('id', $row->id)->where($older, $row->{$older})->whereNull($seconds)
                                ->update([$seconds => EventTime::seconds($moments[0], EventTime::LATER)]);
                        }
                    }
                });
        }
    }

    public function down(): void
    {
        foreach (self::COLUMNS as $table => [, $seconds]) {
            if (Schema::hasTable($table) && Schema::hasColumn($table, $seconds)) {
                Schema::table($table, static fn (Blueprint $t) => $t->dropColumn($seconds));
            }
        }
    }
};
