<?php

namespace Elcreator\aFina\Console;

use Elcreator\aFina\Connections\ConnectionException;
use Elcreator\aFina\Connections\ConnectionManager;

/** Deletes a connection nothing depends on any more; refused with the reasons otherwise. */
class ConnectionDeleteCommand extends ConnectionCommand
{
    protected $signature = 'afina:connection:delete
        {connection : Connection id}
        {--force : Confirm: the connection and its secrets are gone for good}';

    protected $description = 'Delete an aFina connection that no delivery, operation, payment, external reference or poller depends on.';

    protected function perform(ConnectionManager $manager): int
    {
        if (!$this->option('force')) {
            throw new ConnectionException('Deleting cannot be undone; repeat with --force. afina:connection:disable keeps the connection.');
        }

        $id = (string) $this->argument('connection');
        $manager->delete($id, null, self::ACTOR);
        $this->line("Connection {$id} deleted.");

        return self::SUCCESS;
    }
}
