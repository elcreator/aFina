<?php

namespace Elcreator\aFina\Console;

use Elcreator\aFina\Privacy\SharedSubject;
use Elcreator\aFina\Privacy\SubjectData;

/** Counts where the subject's data is held, here and in packages that answer evo.SubjectData; prints no personal data. */
class SubjectFindCommand extends SubjectCommand
{
    protected $signature = 'afina:subject:find' . self::SUBJECT_OPTIONS;

    protected $description = 'Locate a data subject in refs, receipts, deliveries, facts and events.';

    public function handle(SubjectData $data, SharedSubject $shared = new SharedSubject()): int
    {
        $subject = $this->subject();

        if ($subject === null) {
            return self::FAILURE;
        }

        $this->emailUsersLine();
        $found = $data->find($subject);
        foreach ($found['rows'] as $location => $rows) {
            $this->line(sprintf('%-17s %d', $location, count($rows)));
        }
        $this->reviewLines($found['needs_review']);

        $this->packageLines($shared->ask('find', $this->sharedSubject(), false));

        return self::SUCCESS;
    }
}
