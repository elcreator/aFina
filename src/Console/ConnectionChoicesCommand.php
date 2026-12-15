<?php

namespace Elcreator\aFina\Console;

use Elcreator\aFina\Connections\ConnectionManager;

class ConnectionChoicesCommand extends ConnectionCommand
{
    protected $signature = 'afina:connection:choices {connection : Connection id} {field : Setting chosen after connecting} {--search= : Only choices containing this text} {--offset=0 : Skip this many matching choices}';

    protected $description = 'List the values the provider offers for a setting chosen after connecting (read only).';

    protected function perform(ConnectionManager $manager): int
    {
        $page = $manager->choicePage((string) $this->argument('connection'), (string) $this->argument('field'), (string) $this->option('search'), (int) $this->option('offset'));

        foreach ($page['choices'] as $choice) {
            $this->line($choice['value'] . "\t" . $choice['label']);
        }

        if ($page['incomplete']) {
            $this->warn('Incomplete list: ' . count($page['choices']) . ' shown from offset ' . $page['offset'] . ' of ' . $page['total'] . '. Use --search or --offset to see the rest.');
        }

        return self::SUCCESS;
    }
}
