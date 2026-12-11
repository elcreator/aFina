<?php

namespace Elcreator\aFina\Console;

use Elcreator\aFina\Privacy\SubjectData;

/**
 * Pages through the rows to review of one location for the subject, or with --erasure the rows an erasure left:
 * primary key and reason only, never content. With --erasure, --keep or --erase records the decision on one row;
 * erase changes nothing without --force.
 */
class SubjectReviewCommand extends SubjectCommand
{
    protected $signature = 'afina:subject:review' . self::SUBJECT_OPTIONS . '
        {--erasure= : Erasure id: list the rows that erasure left instead of naming a subject}
        {--location= : Location to review, such as webhook_receipts}
        {--after= : Cursor: list rows after this id (the next cursor of the previous page)}
        {--limit=200 : Rows per page, at most 500}
        {--keep= : Row id of the erasure to keep (needs --reason)}
        {--erase= : Row id of the erasure to erase (needs --reason and --force)}
        {--actor= : Who decided}
        {--reason= : Why (recorded with the decision)}
        {--force : Erase the row; without it nothing changes}';

    protected $description = 'Page through the rows that hold an id of a data subject without a typed match.';

    public function handle(SubjectData $data): int
    {
        $erasure = trim((string) $this->option('erasure'));
        $subject = $erasure !== '' ? $erasure : $this->subject();

        if ($subject === null) {
            return self::FAILURE;
        }

        $keep = trim((string) $this->option('keep'));
        $erase = trim((string) $this->option('erase'));

        if ($keep !== '' || $erase !== '') {
            return $this->decide($data, $erasure, $keep, $erase);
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

    private function decide(SubjectData $data, string $erasure, string $keep, string $erase): int
    {
        if ($erasure === '' || ($keep !== '' && $erase !== '')) {
            $this->error('Decide one row at a time, of an erasure: --erasure with --keep or --erase.');

            return self::FAILURE;
        }

        $location = trim((string) $this->option('location'));

        if ($erase !== '' && !$this->option('force')) {
            $this->warn("Nothing erased. Repeat with --force to erase {$location} row {$erase}; this cannot be undone.");

            return self::FAILURE;
        }

        try {
            $decided = $data->decide($erasure, $location, $keep !== '' ? $keep : $erase, $keep !== '' ? 'keep' : 'erase',
                (string) $this->option('actor'), (string) $this->option('reason'));
        } catch (\InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info(sprintf('[afina:subject:review] %s %s %s', $decided['decision'], $decided['location'], $decided['id']));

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
