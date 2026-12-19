<?php

namespace Elcreator\aFina\Console;

use Elcreator\aFina\Connections\ConnectionManager;

/** Creates a connection managed in the manager (not in config) and checks it. */
class ConnectionCreateCommand extends ConnectionCommand
{
    protected $signature = 'afina:connection:create
        {provider : Provider id, as afina.connection.list lists them}
        {--type= : Connection type; the provider\'s own by default}
        {--environment= : live or test (as the provider offers); live by default}
        {--account= : Account key at the provider}
        {--config=* : Setting as key=value}
        {--stdin : Read secrets from standard input, a JSON object or key=value lines}
        {--secret-env=* : Secret from an environment variable, as secret=ENV_NAME}';

    protected $description = 'Create an aFina connection from the provider\'s field schema; secrets only from stdin or env.';

    protected function perform(ConnectionManager $manager): int
    {
        return $this->report($manager->create(
            (string) $this->argument('provider'),
            (string) $this->option('type'),
            (string) $this->option('environment'),
            (string) $this->option('account'),
            $this->pairs('config'),
            $this->secrets((bool) $this->option('stdin'), 'secret-env'),
            self::ACTOR,
        ));
    }
}
