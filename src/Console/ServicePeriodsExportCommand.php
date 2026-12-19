<?php

namespace Elcreator\aFina\Console;

use Elcreator\aFina\ServicePeriods\ServicePeriodExport;
use Illuminate\Console\Command;

/** Writes the recorded service periods as CSV for the accountant. Reads only. */
class ServicePeriodsExportCommand extends Command
{
    protected $signature = 'afina:service-periods:export
        {file : Where to write the CSV; an existing file is not replaced}
        {--environment=live : live or test}
        {--from= : Only service on or after this day (Y-m-d); unknown dates stay in}
        {--to= : Only service on or before this day (Y-m-d); unknown dates stay in}';

    protected $description = 'Export service periods of subscriptions, their changes and credits as CSV for the accountant.';

    public function handle(ServicePeriodExport $export): int
    {
        $file = (string) $this->argument('file');
        $environment = (string) $this->option('environment');
        $day = fn (string $name): ?string => trim((string) $this->option($name)) === '' ? null : trim((string) $this->option($name));

        if (!in_array($environment, ['live', 'test'], true)) {
            $this->error('[afina:service-periods:export] --environment is live or test.');

            return self::FAILURE;
        }

        $stream = file_exists($file) ? false : @fopen($file, 'x');

        if ($stream === false) {
            $this->error('[afina:service-periods:export] the file exists already or cannot be written.');

            return self::FAILURE;
        }

        try {
            $count = $export->csv($stream, $environment, $day('from'), $day('to'));
        } catch (\Throwable $e) {
            fclose($stream);
            unlink($file); // half an export looks like a whole one

            if (!$e instanceof \InvalidArgumentException) {
                throw $e;
            }

            $this->error('[afina:service-periods:export] ' . $e->getMessage());

            return self::FAILURE;
        }

        fclose($stream);
        $this->info("[afina:service-periods:export] {$count} entries written. Service dates only: nothing is spread over accounting periods.");

        return self::SUCCESS;
    }
}
