<?php

namespace Elcreator\aFina\Reconciliation;

/** An announced export of one entity; Reconciliation::beginWrite() hands it out. */
final readonly class WriteTicket
{
    public function __construct(public string $recordId, public string $key)
    {
    }
}
