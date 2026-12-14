<?php

namespace Elcreator\aFina\Console;

use Elcreator\aFina\Connections\ConnectionManager;

class ConnectionChoicesCommand extends ConnectionCommand
{
    protected $signature = 'afina:connection:choices {connection : Connection id} {field : Setting chosen after connecting}';

    protected $description = 'List the values the provider offers for a setting chosen after connecting (read only).';

    protected function perform(ConnectionManager $manager): int
    {
        foreach ($manager->fieldChoices((string) $this->argument('connection'), (string) $this->argument('field')) as $choice) {
            $this->line($choice['value'] . "\t" . $choice['label']);
        }

        return self::SUCCESS;
    }
}
