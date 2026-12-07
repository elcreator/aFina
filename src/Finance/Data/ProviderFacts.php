<?php

namespace Elcreator\aFina\Finance\Data;

/** What normalize() found in one verified notification; empty for event types Finance ignores. */
final readonly class ProviderFacts
{
    /** @var list<ProviderFact> */
    public array $facts;

    public function __construct(ProviderFact ...$facts)
    {
        $this->facts = array_values($facts);
    }

    public static function none(): self
    {
        return new self();
    }

    public function isEmpty(): bool
    {
        return $this->facts === [];
    }
}
