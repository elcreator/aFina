<?php

namespace Elcreator\aFina\Console;

use Elcreator\aFina\Privacy\SharedSubject;
use Elcreator\aFina\Privacy\SubjectData;

/**
 * Prints everything held about the subject as JSON. The output is personal data. With
 * `privacy.shared_subject` on, `packages` holds what other packages exported for the subject.
 */
class SubjectExportCommand extends SubjectCommand
{
    protected const SHARED_ACTION = 'export';

    protected $signature = 'afina:subject:export' . self::SUBJECT_OPTIONS;

    protected $description = 'Export all data held about a data subject as JSON.';

    public function handle(SubjectData $data, SharedSubject $shared = new SharedSubject()): int
    {
        $subject = $this->subject();

        if ($subject === null) {
            return self::FAILURE;
        }

        $export = $data->export($subject);

        if ($this->looksUpEmail()) {
            $export['evo_users_by_email'] = $this->emailUsers();

            if ($export['evo_users_by_email'] === []) {
                $export['evo_users_by_email_note'] = 'No Evolution CMS user has this email.';
            }
        }

        if (SharedSubject::shares('export')) {
            $export['packages'] = $shared->ask('export', $this->sharedSubject(), false);
        } elseif (SharedSubject::hasListeners()) {
            // Stdout stays JSON, so the note goes into it.
            $export['packages_not_asked'] = 'Export is shared with other packages only with privacy.shared_subject on.';
        }

        $this->line(json_encode($export, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));

        return self::SUCCESS;
    }
}
