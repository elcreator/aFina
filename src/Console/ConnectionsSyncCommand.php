<?php

namespace Elcreator\aFina\Console;

use Elcreator\aFina\Connections\ConnectionConfigSync;
use Illuminate\Console\Command;
use Illuminate\Container\Container;

/**
 * Applies `cms.settings.aFina.connections` (see ConnectionConfigSync). Not scheduled: run it by
 * hand or from the deploy script. Prints config keys and outcomes, never a secret. Disables only
 * connections of the providers listed in the entries, or of those given with --provider.
 */
class ConnectionsSyncCommand extends Command
{
    protected $signature = 'afina:connections:sync
        {--provider=* : Only these providers: entries of others are skipped, and their connections left alone}';

    protected $description = 'Create, update and disable the aFina connections declared in config; secrets from env.';

    public function handle(ConnectionConfigSync $sync): int
    {
        $app = Container::getInstance();
        $entries = $app->bound('config') ? $app['config']->get('cms.settings.aFina.connections', []) : [];

        if (!is_array($entries)) {
            $this->error('cms.settings.aFina.connections is a list of connections.');

            return self::FAILURE;
        }

        $providers = array_values(array_filter(array_map('trim', (array) $this->option('provider')), static fn (string $p) => $p !== ''));
        $report = $sync->sync($entries, 'config', $providers === [] ? null : $providers);

        foreach (['created', 'updated', 'disabled', 'unchanged', 'skipped'] as $outcome) {
            foreach ($report[$outcome] as $key) {
                $this->line(sprintf('%-9s %s', $outcome, $key));
            }
        }

        foreach ($report['warnings'] as $warning) {
            $this->warn($warning);
        }

        foreach ($report['failed'] as $key => $message) {
            $this->error("failed    {$key}: {$message}");
        }

        return $report['failed'] === [] ? self::SUCCESS : self::FAILURE;
    }
}
