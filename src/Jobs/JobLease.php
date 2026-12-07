<?php

namespace Elcreator\aFina\Jobs;

/** One claim of a job generation. Only the holder of the current token can complete it. */
final readonly class JobLease
{
    public function __construct(
        public JobId $id,
        public string $token,
        public int $attempts,
        public int $generation,
        public \DateTimeInterface $until,
        public JobRequest $request,
    ) {
    }
}
