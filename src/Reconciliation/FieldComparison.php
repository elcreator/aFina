<?php

namespace Elcreator\aFina\Reconciliation;

/** One field of a Comparison. */
final readonly class FieldComparison
{
    /**
     * @param string $classification one of Classification's, without `missing`
     * @param bool $localChanged proven to differ from what was agreed; false when unknown
     * @param bool $externalChanged likewise
     * @param bool|null $equal whether both sides are the same now; null when nobody can say
     * @param bool $followed the external side owns the field: no decision is needed
     * @param bool $unverified it, or an optional column of it, could not be compared
     * @param list<string> $columns the columns of rows that could not be compared
     */
    public function __construct(
        public FieldSpec $field,
        public string $classification,
        public bool $localChanged,
        public bool $externalChanged,
        public ?bool $equal,
        public bool $followed,
        public bool $unverified,
        public array $columns = [],
    ) {
    }
}
