<?php

namespace Elcreator\aFina\Console;

use Elcreator\aFina\Connections\ConnectionManager;

class ConnectionDisableCommand extends ConnectionCommand
{
    protected $signature = 'afina:connection:disable {connection : Connection id} {--reason= : Why; shown with the status}';

    protected $description = 'Disable an aFina connection; it stays, with its settings and secrets.';

    protected function perform(ConnectionManager $manager): int
    {
        $connection = $manager->disable((string) $this->argument('connection'), null, (string) $this->option('reason'));
        $this->line("Connection {$connection->id()}: status {$connection->status()}.");

        return self::SUCCESS;
    }
}
