<?php

namespace Elcreator\aFina\Documents;

/** A lifecycle move DocumentStatus does not allow and the document never made, such as cancelled -> issued; nothing changed. */
final class DocumentTransitionException extends DocumentException
{
    public function __construct(public readonly string $from, public readonly string $to)
    {
        parent::__construct("A document's lifecycle cannot move from {$from} to {$to}.");
    }
}
