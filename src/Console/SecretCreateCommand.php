<?php

namespace Elcreator\aFina\Console;

use Elcreator\aFina\Security\Crypt;
use Elcreator\aFina\Security\SecretProvisioner;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Creates core/custom/afina.secret when no encryption key is configured, as the key migration does on install; for a
 * site where that migration could not. Never overwrites a key and never prints one.
 */
class SecretCreateCommand extends Command
{
    protected $signature = 'afina:secret:create';

    protected $description = 'Create the aFina encryption key file core/custom/afina.secret when no key is configured.';

    public function handle(): int
    {
        $outcome = SecretProvisioner::provision(DB::connection());

        if ($outcome === SecretProvisioner::CONFIGURED) {
            $this->info('[afina:secret:create] a key is already configured (' . Crypt::source() . '); nothing changed.');

            return self::SUCCESS;
        }

        if ($outcome === SecretProvisioner::CREATED) {
            $this->info('[afina:secret:create] created core/custom/afina.secret. Make sure the user the site and its cron '
                . 'run as can read it.');

            return self::SUCCESS;
        }

        $this->error('[afina:secret:create] ' . SecretProvisioner::advice($outcome));

        return self::FAILURE;
    }
}
