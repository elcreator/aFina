<?php

namespace Elcreator\aFina\Console;

use Elcreator\aFina\Security\Crypt;
use Elcreator\aFina\Settings\SettingChanges;
use Elcreator\aFina\Settings\SettingHistory;
use Illuminate\Console\Command;

/**
 * Applies the planned changes of settings whose business date has come, and records settings that were changed past
 * aFina or in their files. Scheduled every minute through the CMS scheduler; safe to run by hand or twice at once.
 */
class SettingsActivateCommand extends Command
{
    protected $signature = 'afina:settings:activate';

    protected $description = 'Apply planned changes of accounting settings that are due, and record changes made outside aFina.';

    public function handle(SettingChanges $changes, SettingHistory $history): int
    {
        if (!$history->installed()) {
            $this->warn('[afina:settings:activate] run the aFina migrations first.');

            return self::SUCCESS;
        }

        $report = $changes->activateDue();

        // Reading connections needs the key; Overview and health report a missing one.
        if (Crypt::isConfigured()) {
            $changes->observe();
        }

        $this->info(sprintf('[afina:settings:activate] applied %d, waiting for review %d.', count($report['applied']), count($report['review'])));

        return self::SUCCESS;
    }
}
