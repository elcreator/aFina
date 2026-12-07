<?php

namespace Elcreator\aFina\Console;

use Elcreator\aFina\Connections\ConnectionException;
use Elcreator\aFina\Connections\ConnectionManager;

/** Sets or replaces secrets of a connection, read from stdin or env, and checks it again. */
class ConnectionCredentialsCommand extends ConnectionCommand
{
    protected $signature = 'afina:connection:credentials
        {connection : Connection id}
        {--stdin : Read secrets from standard input, a JSON object or key=value lines}
        {--env=* : Secret from an environment variable, as secret=ENV_NAME}';

    protected $description = 'Set the secrets of an aFina connection (never as arguments) and check it.';

    protected function perform(ConnectionManager $manager): int
    {
        if (!$this->option('stdin') && (array) $this->option('env') === []) {
            throw new ConnectionException('Give the secrets with --stdin or --env=secret=ENV_NAME.');
        }

        return $this->report($manager->setCredentials((string) $this->argument('connection'), $this->secrets((bool) $this->option('stdin'), 'env'), null, self::ACTOR));
    }
}
