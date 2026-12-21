<?php

namespace Elcreator\aFina\ServicePeriods;

use Elcreator\aFina\Events\Money;

/** One service period with everything that was recorded against it, oldest first. */
final readonly class ServicePeriodHistory
{
    /**
     * @param string $key the key() of the original
     * @param ServicePeriodRecord|null $original null while only changes of it are recorded
     * @param list<ServicePeriodRecord> $changes what ended or credited it, and the services that took its place
     */
    public function __construct(public string $key, public ?ServicePeriodRecord $original, public array $changes)
    {
    }

    /**
     * What was sold less what was ended and credited. No earned or deferred amount: those follow from the accounting
     * policy. Null when an amount, or whether it contains tax, is unknown, or when the entries are not alike in it.
     */
    public function remaining(): ?Money
    {
        $first = $this->original?->period;
        $sum = $first?->kind === ServicePeriod::SERVICE && $first->amountIncludesTax !== null ? $first->amount : null;

        foreach ($this->changes as $record) {
            $period = $record->period;

            // A service that took its place has an amount and changes of its own.
            if ($period->kind === ServicePeriod::SERVICE) {
                continue;
            }

            if ($sum === null || $period->kind === ServicePeriod::UNKNOWN || $period->amount?->currency !== $sum->currency
                || $period->amountIncludesTax !== $first->amountIncludesTax) {
                return null;
            }

            $sum = $sum->add($period->amount);
        }

        return $sum;
    }
}
