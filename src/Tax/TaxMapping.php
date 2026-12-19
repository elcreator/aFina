<?php

namespace Elcreator\aFina\Tax;

/** The result of TaxSupport::map() for one line: every component is in `targets` or in `gaps`, by its position. */
final readonly class TaxMapping
{
    /**
     * @param array<int, mixed> $targets
     * @param list<TaxGap> $gaps
     */
    public function __construct(public array $targets, public array $gaps)
    {
    }

    public function complete(): bool
    {
        return $this->gaps === [];
    }

    /** All gaps in one text for a delivery error; empty when complete. */
    public function message(): string
    {
        return implode(' ', array_map(static fn (TaxGap $g) => $g->message(), $this->gaps));
    }
}
