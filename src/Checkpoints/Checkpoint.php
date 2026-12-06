<?php

namespace Elcreator\aFina\Checkpoints;

use Carbon\Carbon;

/** A stored cursor. revision counts saves; 0 means the row exists but was never saved. */
final readonly class Checkpoint
{
    /** @param array<string, mixed> $cursor */
    public function __construct(
        public CheckpointScope $scope,
        public array $cursor,
        public int $revision,
        public ?Carbon $lastSuccessAt,
    ) {
    }

    /** The highest stream position the cursor covers; 0 when it holds none. */
    public function watermark(): int
    {
        $value = $this->cursor[CheckpointRepository::WATERMARK] ?? 0;

        return is_int($value) || (is_string($value) && ctype_digit($value)) ? (int) $value : 0;
    }
}
