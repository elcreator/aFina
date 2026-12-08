<?php

namespace Elcreator\aFina\Console;

use Elcreator\aFina\Documents\DeadlineWatcher;
use Illuminate\Console\Command;

/**
 * Warns about document deadlines that come close and marks the missed ones, publishing their events.
 * Scheduled through the CMS scheduler every `documents.deadlines.every_minutes` minutes; safe to run by
 * hand or twice at once.
 */
class DocumentDeadlinesCommand extends Command
{
    protected $signature = 'afina:documents:deadlines {--limit=500 : Most deadlines to move in this run}';

    protected $description = 'Watch the deadlines of legal documents: publish DocumentDeadlineApproaching and DocumentDeadlineMissed.';

    public function handle(DeadlineWatcher $watcher): int
    {
        $report = $watcher->run(max(1, (int) $this->option('limit')));

        $this->info(sprintf('[afina:documents:deadlines] warned %d, overdue %d, failed %d.', $report['warned'], $report['overdue'], $report['failed']));

        foreach ($report['errors'] as $error) {
            $this->warn('[afina:documents:deadlines] ' . $error);
        }

        return $report['failed'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
