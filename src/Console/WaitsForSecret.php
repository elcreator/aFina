<?php

namespace Elcreator\aFina\Console;

use Elcreator\aFina\Security\Crypt;
use Elcreator\aFina\Security\MissingSecretException;
use Elcreator\aFina\Security\UnreadableSecretException;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * For scheduled commands whose dependencies need the encryption key: while none is configured, or its file cannot be
 * read by this user, they skip with one line instead of failing every minute; Overview and `afina.health` report the
 * key's state. Checked before handle() is called, because resolving its parameters is what throws. A malformed key
 * still fails loudly.
 */
trait WaitsForSecret
{
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $this->laravel->make(Crypt::class);
        } catch (MissingSecretException) {
            $this->warn('[' . $this->getName() . '] skipped: no encryption key is configured (AFINA_SECRET or '
                . 'core/custom/afina.secret). php artisan afina:secret:create creates the key file.');

            return self::SUCCESS;
        } catch (UnreadableSecretException) {
            $this->warn('[' . $this->getName() . '] skipped: this user cannot read core/custom/afina.secret.');

            return self::SUCCESS;
        }

        return parent::execute($input, $output);
    }
}
