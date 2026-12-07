<?php

namespace Elcreator\aFina\Jobs;

/** Counters of a drain run. */
final class JobReport
{
    public int $claimed = 0;
    public int $succeeded = 0;
    public int $retried = 0;
    public int $dead = 0;
    public int $cancelled = 0;
    /** Completions rejected because the lease had been taken over. */
    public int $fenced = 0;
    /** Pending generations queued after their predecessor settled. */
    public int $requeued = 0;

    public function record(string $result): void
    {
        match ($result) {
            JobStatus::SUCCEEDED => $this->succeeded++,
            JobStatus::RETRY => $this->retried++,
            JobStatus::DEAD => $this->dead++,
            JobStatus::CANCELLED => $this->cancelled++,
            JobWorker::FENCED => $this->fenced++,
        };
    }

    public function add(self $other): void
    {
        foreach (get_object_vars($other) as $name => $value) {
            $this->{$name} += $value;
        }
    }

    /** @return array<string, int> */
    public function toArray(): array
    {
        return get_object_vars($this);
    }
}
