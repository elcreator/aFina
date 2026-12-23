<?php

namespace Elcreator\aFina\Review;

/** One review with both sides field by field and what happened before. Hidden values are masked already. */
final readonly class ReviewCase
{
    /** The personal values are shown as read now. */
    public const SHOWN = 'shown';
    /** They are shown, and one side is not any more as the review says. */
    public const CHANGED = 'changed';
    /** They could not be read now. */
    public const FAILED = 'failed';

    /**
     * @param list<array{field: string, status: string, differs: bool, values?: array<string, ?string>, rows?: list<array<string, mixed>>, same_rows?: int, more_rows?: int}> $fields
     *        `values` by side: local, agreed_local, agreed_external, external. `rows` as RowDiff has them
     * @param list<array{event: string, action: ?string, actor: ?string, at: string, revision: int, reason: ?string, evidence: ?string, inputs: array<string, string|bool>}> $history
     *        newest first; reason, evidence and inputs are what people wrote, so they are shown to who may decide only
     * @param bool $hasPersonal whether there are personal values that can be asked for
     * @param string|null $personal how that went, null when nobody asked
     * @param ReviewTable|null $table plain rows to look at, shown without a comparison
     */
    public function __construct(
        public ReviewItem $item,
        public array $fields = [],
        public array $history = [],
        public bool $hasPersonal = false,
        public ?string $personal = null,
        public ?ReviewTable $table = null,
    ) {
    }
}
