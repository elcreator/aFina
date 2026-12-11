<?php

namespace Elcreator\aFina\Console;

use Elcreator\aFina\Privacy\SubjectData;

/**
 * Pages through the rows to review of one location for the subject, or with --erasure the rows an erasure left:
 * primary key and reason only, never content.
 */
class SubjectReviewCommand extends SubjectCommand
{
    protected $signature = 'afina:subject:review' . self::SUBJECT_OPTIONS . '
        {--erasure= : Erasure id: list the rows that erasure left instead of naming a subject}
        {--location= : Location to review, such as webhook_receipts}
        {--after= : Cursor: list rows after this id (the next cursor of the previous page)}
        {--limit=200 : Rows per page, at most 500}';

    protected $description = 'Page through the rows that hold an id of a data subject without a typed match.';

    public function handle(SubjectData $data): int
    {
        $erasure = trim((string) $this->option('erasure'));
        $subject = $erasure !== '' ? $erasure : $this->subject();

        if ($subject === null) {
            return self::FAILURE;
        }

        $after = trim((string) $this->option('after'));

        try {
            $page = $data->review($subject, trim((string) $this->option('location')), $after === '' ? null : $after, (int) $this->option('limit'));
        } catch (\InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->pageLines($page);

        return self::SUCCESS;
    }

    /** @param array{rows: list<array{id: string, reason: string}>, next: ?string} $page */
    private function pageLines(array $page): void
    {
        foreach ($page['rows'] as $row) {
            $this->line(sprintf('%s %s', $row['id'], $row['reason']));
        }

        $this->line($page['next'] === null ? 'end of list' : 'next: --after=' . $page['next']);
    }
}
