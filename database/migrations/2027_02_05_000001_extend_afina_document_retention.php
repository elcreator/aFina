<?php

use Elcreator\aFina\Documents\DocumentDates;
use Elcreator\aFina\Documents\DocumentRetention;
use Elcreator\aFina\ServicePeriods\ServicePeriod;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Documents issued before retention counted from the period they relate to: a last day that came too early moves later, by
 * the years between the year of issue and the year they relate to. So each keeps the number of years it was recorded with,
 * whatever the setting says now. None moves earlier, an open end stays open, and nothing is announced.
 *
 * All or nothing, since a row does not tell whether it was moved: a second run would keep it a year too long.
 */
return new class extends Migration {
    private const TABLE = 'afina_documents';

    public function up(): void
    {
        if (!Schema::hasTable(self::TABLE)) {
            return;
        }

        $periods = Schema::hasColumn(self::TABLE, 'service_periods') ? ['service_periods'] : [];

        DB::connection()->transaction(static fn () => DB::table(self::TABLE)->select(['id', 'kind', 'dates', 'retain_until', ...$periods])->whereNotNull('retain_until')->whereNotNull('dates')
            ->chunkById(500, static function ($rows) {
                foreach ($rows as $row) {
                    $later = self::yearsAfterIssue($row);

                    if ($later > 0) {
                        $until = ((int) substr((string) $row->retain_until, 0, 4) + $later) . substr((string) $row->retain_until, 4, 6);
                        DB::table(self::TABLE)->where('id', $row->id)->update(['retain_until' => $until]);
                    }
                }
            }));
    }

    public function down(): void
    {
        // A document is not kept shorter again.
    }

    private static function yearsAfterIssue(object $row): int
    {
        $dates = json_decode((string) $row->dates, true);
        $periods = json_decode((string) ($row->service_periods ?? ''), true);

        try {
            $day = DocumentRetention::relatesTo((string) $row->kind,
                new DocumentDates($dates['time_zone'], $dates['issue'] ?? null, $dates['supply'] ?? null, $dates['tax_point'] ?? null, $dates['payment'] ?? null),
                is_array($periods) ? array_map(ServicePeriod::fromArray(...), $periods) : null);

            return $day === null ? 0 : (int) substr($day, 0, 4) - (int) substr($dates['issue'], 0, 4);
        } catch (\Throwable) {
            return 0; // unreadable: the last day it has stays
        }
    }
};
