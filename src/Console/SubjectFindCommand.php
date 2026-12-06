<?php

namespace Elcreator\aFina\Console;

use Elcreator\aFina\Privacy\SubjectData;

/** Counts where the subject's data is held; prints no personal data. */
class SubjectFindCommand extends SubjectCommand
{
    protected $signature = 'afina:subject:find
        {--local=* : Local identity as type:id}
        {--external=* : External id}
        {--provider= : Limit refs to a provider}';

    protected $description = 'Locate a data subject in refs, receipts, deliveries, facts and events.';

    public function handle(SubjectData $data): int
    {
        $subject = $this->subject();

        if ($subject === null) {
            return self::FAILURE;
        }

        foreach ($data->counts($subject) as $location => $count) {
            $this->line(sprintf('%-17s %d', $location, $count));
        }

        return self::SUCCESS;
    }
}
