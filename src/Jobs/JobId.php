<?php

namespace Elcreator\aFina\Jobs;

/** The logical job id (a UUID), the same whichever backend runs the job. */
final readonly class JobId implements \Stringable
{
    public function __construct(public string $value)
    {
        if (!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $value)) {
            throw new JobException('A job id is a lowercase UUID.');
        }
    }

    public function __toString(): string
    {
        return $this->value;
    }
}
