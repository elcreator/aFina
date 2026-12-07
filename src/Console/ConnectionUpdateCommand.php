<?php

namespace Elcreator\aFina\Console;

use Elcreator\aFina\Connections\ConnectionManager;

/** Changes settings of a connection; the settings not named keep their value. */
class ConnectionUpdateCommand extends ConnectionCommand
{
    protected $signature = 'afina:connection:update
        {connection : Connection id}
        {--config=* : Setting as key=value}
        {--unset=* : Setting to remove}
        {--revision= : Config revision you saw; the current one by default}';

    protected $description = 'Change settings of an aFina connection and check it again.';

    protected function perform(ConnectionManager $manager): int
    {
        $connection = $manager->get((string) $this->argument('connection'));
        $config = array_diff_key(array_replace($connection->config(), $this->pairs('config')), array_flip(array_map('strval', (array) $this->option('unset'))));

        return $this->report($manager->update(
            $connection->id(),
            $this->revision($this->option('revision')) ?? $connection->configRevision(),
            $config,
            [],
            self::ACTOR,
        ));
    }
}
