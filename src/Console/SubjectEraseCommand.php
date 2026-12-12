<?php

namespace Elcreator\aFina\Console;

use Elcreator\aFina\Privacy\SharedSubject;
use Elcreator\aFina\Privacy\SubjectData;

/**
 * Erases the subject's personal data, leaving an audited tombstone. Without --force it only reports.
 * With `privacy.shared_subject` on, packages that answer evo.SubjectData erase theirs too (after
 * aFina's own erasure) or, without --force, report what they would erase.
 */
class SubjectEraseCommand extends SubjectCommand
{
    protected const SHARED_ACTION = 'erase';

    protected $signature = 'afina:subject:erase' . self::SUBJECT_OPTIONS . '
        {--actor= : Who requested the erasure}
        {--reason= : Why (recorded in the audit)}
        {--force : Erase; without it nothing changes}';

    protected $description = 'Erase a data subject: personal data is replaced by a tombstone and an audit record.';

    public function handle(SubjectData $data, SharedSubject $shared = new SharedSubject()): int
    {
        $subject = $this->subject();

        if ($subject === null) {
            return self::FAILURE;
        }

        $this->emailUsersLine();

        if (!$this->option('force')) {
            $found = $data->find($subject);
            foreach ($found['rows'] as $location => $rows) {
                $this->line(sprintf('%-17s %d', $location, count($rows)));
            }
            $this->reviewLines($found['needs_review'], true);

            $this->shared($shared, true);
            $this->warn('Nothing erased. Repeat with --force, --actor and --reason to erase.');

            return self::FAILURE;
        }

        try {
            $result = $data->erase($subject, (string) $this->option('actor'), (string) $this->option('reason'));
        } catch (\InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info("[afina:subject:erase] erasure {$result['erasure_id']}");

        foreach ($result['summary'] as $location => $count) {
            $this->line(sprintf('%-17s %d', $location, $count));
        }
        $this->reviewLines($result['needs_review'], true, $result['erasure_id']);

        $this->shared($shared, false, [
            'actor' => trim((string) $this->option('actor')),
            'reason' => trim((string) $this->option('reason')),
            'erasure_id' => $result['erasure_id'],
        ], $data, $result['erasure_id']);

        return self::SUCCESS;
    }

    private function shared(SharedSubject $shared, bool $dryRun, array $extra = [], ?SubjectData $data = null, ?string $erasureId = null): void
    {
        if (!SharedSubject::shares('erase')) {
            $this->notShared();

            return;
        }

        $answers = $shared->ask('erase', $this->sharedSubject(), $dryRun, $extra);
        $this->packageLines($answers, $dryRun ? 'found' : 'erased');

        $review = [];
        foreach ($answers as $a) {
            if ($data !== null && $erasureId !== null && !empty($a['needs_review'])) {
                $review = SubjectData::mergeReview($review, $data->addPackageReview($erasureId, $a['package'], $a['needs_review'], $a['needs_review_overflow'] ?? 0));
            }
        }

        if ($review !== []) {
            $this->reviewLines($review, true, $erasureId);
        }
    }
}
