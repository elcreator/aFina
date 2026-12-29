<?php

use Elcreator\aFina\Documents\DocumentDates;
use Elcreator\aFina\Documents\DocumentRetention;
use Elcreator\aFina\ServicePeriods\ServicePeriod;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Documents issued before retention counted from the period they relate to: a last day that came too early moves later, by
 * the years between the year of issue and the year they relate to. So each keeps the number of years it was recorded with,
 * whatever the setting says now. None moves earlier, an open end stays open, and nothing is announced.
 *
 * `retention_year` is the year the last day counts from. A row without it was not looked at yet, so any run can be repeated.
 */
return new class extends Migration {
    private const TABLE = 'afina_documents';
    private const COLUMN = 'retention_year';

    public function up(): void
    {
        if (!Schema::hasTable(self::TABLE)) {
            return;
        }

        if (!Schema::hasColumn(self::TABLE, self::COLUMN)) {
            Schema::table(self::TABLE, static function (Blueprint $table) {
                $table->unsignedSmallInteger(self::COLUMN)->nullable();
            });
        }

        $periods = Schema::hasColumn(self::TABLE, 'service_periods') ? ['service_periods'] : [];

        DB::table(self::TABLE)->select(['id', 'kind', 'dates', 'retain_until', ...$periods])->whereNotNull('retain_until')->whereNotNull('dates')->whereNull(self::COLUMN)
            ->chunkById(500, static function ($rows) {
                foreach ($rows as $row) {
                    [$issued, $year] = self::years($row);

                    if ($year === null) {
                        continue;
                    }

                    // In one statement with the year. A later end than the rule needs stays, and so does its year.
                    $until = ((int) substr((string) $row->retain_until, 0, 4) + max(0, $year - $issued)) . substr((string) $row->retain_until, 4, 6);
                    DB::table(self::TABLE)->where('id', $row->id)->whereNull(self::COLUMN)->update(['retain_until' => $until, self::COLUMN => max($year, $issued)]);
                }
            });
    }

    public function down(): void
    {
        // A document is not kept shorter again, and its year stays, so that it is not moved twice.
    }

    /** @return array{?int, ?int} the year of issue and the one it relates to */
    private static function years(object $row): array
    {
        $dates = json_decode((string) $row->dates, true);
        $periods = json_decode((string) ($row->service_periods ?? ''), true);

        try {
            $year = DocumentRetention::yearOf((string) $row->kind,
                new DocumentDates($dates['time_zone'], $dates['issue'] ?? null, $dates['supply'] ?? null, $dates['tax_point'] ?? null, $dates['payment'] ?? null),
                is_array($periods) ? array_map(ServicePeriod::fromArray(...), $periods) : null);

            return $year === null ? [null, null] : [(int) substr($dates['issue'], 0, 4), $year];
        } catch (\Throwable) {
            return [null, null]; // unreadable: the last day it has stays
        }
    }
};
