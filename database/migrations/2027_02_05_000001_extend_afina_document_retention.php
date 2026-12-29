<?php

use Elcreator\aFina\Documents\DocumentDates;
use Elcreator\aFina\Documents\DocumentRetention;
use Elcreator\aFina\ServicePeriods\ServicePeriod;
use Illuminate\Container\Container;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Documents issued before retention counted from the period they relate to: a last day that came too early moves later.
 * None moves earlier, an open end stays open, and nothing is announced. A second run finds nothing to move.
 */
return new class extends Migration {
    private const TABLE = 'afina_documents';

    public function up(): void
    {
        $app = Container::getInstance();
        $settings = $app->bound('config') ? $app->make('config')->get('cms.settings.aFina.documents') : null;

        if (!is_array($settings) || !Schema::hasTable(self::TABLE)) {
            return;
        }

        $retention = DocumentRetention::fromSettings($settings);
        $periods = Schema::hasColumn(self::TABLE, 'service_periods') ? ['service_periods'] : [];

        DB::table(self::TABLE)->select(['id', 'jurisdiction', 'kind', 'dates', 'retain_until', ...$periods])->whereNotNull('retain_until')->whereNotNull('dates')
            ->chunkById(500, static function ($rows) use ($retention) {
                foreach ($rows as $row) {
                    $until = self::until($retention, $row);

                    if ($until !== null && $until > substr((string) $row->retain_until, 0, 10)) {
                        DB::table(self::TABLE)->where('id', $row->id)->update(['retain_until' => $until]);
                    }
                }
            });
    }

    public function down(): void
    {
        // A document is not kept shorter again.
    }

    private static function until(DocumentRetention $retention, object $row): ?string
    {
        $dates = json_decode((string) $row->dates, true);
        $periods = json_decode((string) ($row->service_periods ?? ''), true);

        try {
            return $retention->for($row->jurisdiction === null ? null : (string) $row->jurisdiction, (string) $row->kind,
                new DocumentDates($dates['time_zone'], $dates['issue'] ?? null, $dates['supply'] ?? null, $dates['tax_point'] ?? null, $dates['payment'] ?? null),
                is_array($periods) ? array_map(ServicePeriod::fromArray(...), $periods) : null)['until'];
        } catch (\Throwable) {
            return null; // unreadable: the last day it has stays
        }
    }
};
