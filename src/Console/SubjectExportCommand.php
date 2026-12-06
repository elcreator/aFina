<?php

namespace Elcreator\aFina\Console;

use Elcreator\aFina\Privacy\SubjectData;

/** Prints everything held about the subject as JSON. The output is personal data. */
class SubjectExportCommand extends SubjectCommand
{
    protected $signature = 'afina:subject:export
        {--local=* : Local identity as type:id}
        {--external=* : External id}
        {--provider= : Limit refs to a provider}';

    protected $description = 'Export all data held about a data subject as JSON.';

    public function handle(SubjectData $data): int
    {
        $subject = $this->subject();

        if ($subject === null) {
            return self::FAILURE;
        }

        $this->line(json_encode($data->export($subject), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));

        return self::SUCCESS;
    }
}
