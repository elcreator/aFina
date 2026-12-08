<?php

namespace Elcreator\aFina\Mappings;

/** One page of MappingRepository::page(); pass $nextCursor back for the next one, null after the last. */
final readonly class MappingPage
{
    /** @param list<MappingValue> $items */
    public function __construct(public array $items, public ?string $nextCursor)
    {
    }
}
