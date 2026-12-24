<?php

namespace Elcreator\aFina\Review;

/** A decision to apply, as {@see ResolvesWithNotice} gets it. Everything in it is checked for shape already. */
final readonly class ReviewDecision
{
    /**
     * @param string $reason '' when none was given
     * @param array<string, string|bool> $inputs the declared keys the operator filled in
     * @param ReviewPreview|null $preview what the operator saw and accepted, for an action with a preview
     */
    public function __construct(
        public string $id,
        public string $action,
        public string $actor,
        public string $reason = '',
        public array $inputs = [],
        public ?ReviewPreview $preview = null,
    ) {
    }
}
