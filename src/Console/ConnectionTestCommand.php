<?php

namespace Elcreator\aFina\Console;

use Elcreator\aFina\Connections\ConnectionManager;

class ConnectionTestCommand extends ConnectionCommand
{
    protected $signature = 'afina:connection:test {connection : Connection id}';

    protected $description = 'Check an aFina connection against its service and record the status.';

    protected function perform(ConnectionManager $manager): int
    {
        return $this->report($manager->test((string) $this->argument('connection'), self::ACTOR));
    }
}
