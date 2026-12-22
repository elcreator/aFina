<?php

namespace Elcreator\aFina\Console;

use Elcreator\aFina\Advice\Questionnaires;
use Elcreator\aFina\Profiles\SettingProfiles;
use Elcreator\aFina\Security\Crypt;
use Elcreator\aFina\Settings\SettingChanges;
use Elcreator\aFina\Settings\SettingHistory;
use Illuminate\Console\Command;
use Illuminate\Container\Container;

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

            // What changed since an approval; a failure here must not hold up the settings themselves.
            try {
                $app = Container::getInstance();
                $flagged = ($app->bound(SettingProfiles::class) ? $app->make(SettingProfiles::class) : new SettingProfiles($app))->check();
            } catch (\Throwable $e) {
                $flagged = 0;
                $this->warn('[afina:settings:activate] approved settings profiles were not checked: ' . (new \ReflectionClass($e))->getShortName() . '.');
            }

            if ($flagged > 0) {
                $this->warn(sprintf('[afina:settings:activate] %d new findings on approved settings profiles.', $flagged));
            }
        }

        // Questions of an expired request to an accountant stop waiting for a response.
        try {
            $app = Container::getInstance();
            ($app->bound(Questionnaires::class) ? $app->make(Questionnaires::class) : new Questionnaires($app))->closeExpired('console');
        } catch (\Throwable $e) {
            $this->warn('[afina:settings:activate] expired requests to an accountant were not closed: ' . (new \ReflectionClass($e))->getShortName() . '.');
        }

        $this->info(sprintf('[afina:settings:activate] applied %d, waiting for review %d.', count($report['applied']), count($report['review'])));

        return self::SUCCESS;
    }
}
