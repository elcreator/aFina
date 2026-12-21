<?php

namespace Elcreator\aFina\ServicePeriods;

/** A report that contradicts the recorded service period. Nothing of the report was stored. */
final class ServicePeriodException extends \RuntimeException
{
    /**
     * @param string $key the ServicePeriod::key() of the period
     * @param list<string> $fields the members that differ; `order` for another order
     */
    public function __construct(public readonly string $key, public readonly array $fields)
    {
        parent::__construct("The service period {$key} is recorded with another " . implode(', ', $fields)
            . '. Record a change of it as an entry of its own that names it as the original.');
    }
}
