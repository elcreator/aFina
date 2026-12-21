<?php

namespace Elcreator\aFina\ServicePeriods;

/** One service period a connector cannot pass on as it is, and why. Nothing about it was replaced or left out. */
final readonly class ServicePeriodGap
{
    /** A fact the connector needs is unknown: `fact` names it. */
    public const FACT_UNKNOWN = 'SERVICE_PERIOD_UNKNOWN';
    /** The target does not take this kind, such as an ended interval. */
    public const KIND = 'SERVICE_PERIOD_KIND_UNSUPPORTED';
    /** The service has no agreed end and the target needs one. */
    public const OPEN_END = 'SERVICE_PERIOD_OPEN_END_UNSUPPORTED';
    /** More intervals on one line than the target takes. */
    public const SEVERAL = 'SERVICE_PERIOD_SEVERAL_UNSUPPORTED';
    public const CODES = [self::FACT_UNKNOWN, self::KIND, self::OPEN_END, self::SEVERAL];

    /** @param string $manualRoute how a person completes it: a translation key of the package or plain text */
    public function __construct(public string $code, public ServicePeriod $period, public string $manualRoute, public ?string $fact = null)
    {
    }

    /** For the operator. */
    public function message(): string
    {
        $p = $this->period;

        return "Service period {$p->key()} (" . ($p->start ?? 'start unknown') . ' to ' . ($p->end ?? 'end unknown') . ') cannot be passed on: ' . match ($this->code) {
            self::FACT_UNKNOWN => "its {$this->fact} is unknown.",
            self::KIND => "the kind {$p->kind} is not supported.",
            self::OPEN_END => 'it has no agreed end.',
            default => 'the line has more service periods than the target takes.',
        };
    }
}
