<?php

namespace Elcreator\aFina\Console;

use Elcreator\aFina\Setup\SetupHealth;
use Elcreator\aFina\Setup\SetupStatus;
use Illuminate\Console\Command;

/**
 * Runs the setup checks. The CMS scheduler runs it with --due every minute: it then does something only after a
 * setting changed or when the answers are older than `setup.every_minutes`. Calls no service.
 */
class SetupCheckCommand extends Command
{
    protected $signature = 'afina:setup:check {--due : Only when a setting changed or the last run is old}';

    protected $description = 'Check the accounting setup: connections, mappings, invoicing rules, permissions, refunds and open decisions.';

    public function handle(SetupHealth $health): int
    {
        if (!$health->installed()) {
            if ($this->option('due')) {
                return self::SUCCESS;
            }

            $this->error('[afina:setup:check] Run the aFina migrations first.');

            return self::FAILURE;
        }

        if ($this->option('due')) {
            if (!$health->runIfDue((int) $this->laravel['config']->get('cms.settings.aFina.setup.every_minutes', 15), 'schedule')) {
                return self::SUCCESS;
            }
        } else {
            $health->run('console');
        }

        $counts = array_count_values(array_map(static fn ($row) => $row->status()->value, $health->rows()));
        $this->info('[afina:setup:check] ' . implode(', ', array_map(static fn (SetupStatus $s) => $s->value . ' ' . ($counts[$s->value] ?? 0), SetupStatus::cases())) . '.');

        return self::SUCCESS;
    }
}
