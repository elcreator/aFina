<?php

namespace Elcreator\aFina\Obligations;

/** One page of a source's duties, oldest first. */
final readonly class ObligationPage
{
    /** @param list<Obligation> $items */
    public function __construct(public array $items, public bool $hasMore = false)
    {
    }
}
