<?php

namespace Elcreator\aFina\Console;

use Elcreator\aFina\Connections\ConnectionManager;

class ConnectionEnableCommand extends ConnectionCommand
{
    protected $signature = 'afina:connection:enable {connection : Connection id}';

    protected $description = 'Enable a disabled aFina connection and check it.';

    protected function perform(ConnectionManager $manager): int
    {
        return $this->report($manager->enable((string) $this->argument('connection'), null, self::ACTOR));
    }
}
