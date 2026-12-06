<?php

namespace Elcreator\aFina\Console;

use Elcreator\aFina\Privacy\SubjectData;

/** Erases the subject's personal data, leaving an audited tombstone. Without --force it only reports. */
class SubjectEraseCommand extends SubjectCommand
{
    protected $signature = 'afina:subject:erase
        {--local=* : Local identity as type:id}
        {--external=* : External id}
        {--provider= : Limit refs to a provider}
        {--actor= : Who requested the erasure}
        {--reason= : Why (recorded in the audit)}
        {--force : Erase; without it nothing changes}';

    protected $description = 'Erase a data subject: personal data is replaced by a tombstone and an audit record.';

    public function handle(SubjectData $data): int
    {
        $subject = $this->subject();

        if ($subject === null) {
            return self::FAILURE;
        }

        if (!$this->option('force')) {
            foreach ($data->counts($subject) as $location => $count) {
                $this->line(sprintf('%-17s %d', $location, $count));
            }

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

        return self::SUCCESS;
    }
}
