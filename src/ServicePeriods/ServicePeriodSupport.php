<?php

namespace Elcreator\aFina\ServicePeriods;

/**
 * Which service periods a connector can pass on, declared by the connector itself, and the route for the rest. It
 * describes the connector and says nothing about when income is recognised.
 */
final readonly class ServicePeriodSupport
{
    /** The facts that can be required, as ServicePeriod::unknowns() names them; the kind and the original always are. */
    public const FACTS = ['start', 'end', 'end_included', 'time_zone', 'amount', 'amount_includes_tax'];

    /**
     * @param string $manualRoute how a person completes what is not supported: a translation key of the package
     *        (`package::file.key`) or plain text, up to 500 bytes, as for DeliveryOutcome::permanent()
     * @param list<string> $kinds the kinds it passes on, without UNKNOWN; none when the target has no field for a period
     * @param int $perLine how many entries one line may have
     * @param bool $openEnd whether a service without an agreed end can be passed on
     * @param list<string> $requires FACTS that must be known
     */
    public function __construct(
        public string $manualRoute,
        public array $kinds = [ServicePeriod::SERVICE],
        public int $perLine = 1,
        public bool $openEnd = false,
        public array $requires = ['start', 'end', 'end_included', 'time_zone'],
    ) {
        $errors = array_keys(array_filter([
            'manualRoute says how a person completes it, in up to 500 bytes' => trim($manualRoute) === '' || strlen($manualRoute) > 500,
            'kinds are known ServicePeriod kinds' => array_diff($kinds, array_diff(ServicePeriod::KINDS, [ServicePeriod::UNKNOWN])) !== [],
            'perLine is 1 or more' => $perLine < 1,
            'requires names ' . implode(', ', self::FACTS) => array_diff($requires, self::FACTS) !== [],
        ]));

        if ($errors !== []) {
            throw new \InvalidArgumentException('Invalid service period support: ' . implode('; ', $errors) . '.');
        }
    }

    /**
     * What stands in the way of passing on the periods of one line; empty when nothing does.
     *
     * @param list<ServicePeriod> $periods
     * @return list<ServicePeriodGap>
     */
    public function gaps(array $periods): array
    {
        ServicePeriod::assertList($periods);
        $gaps = [];

        foreach ($periods as $i => $p) {
            $gap = fn (string $code, ?string $fact = null) => new ServicePeriodGap($code, $p, $this->manualRoute, $fact);

            foreach (array_intersect($p->unknowns(), ['kind', 'original', ...$this->requires]) as $fact) {
                $gaps[] = $gap(ServicePeriodGap::FACT_UNKNOWN, $fact);
            }

            if ($p->kind !== ServicePeriod::UNKNOWN && !in_array($p->kind, $this->kinds, true)) {
                $gaps[] = $gap(ServicePeriodGap::KIND);
            }

            if ($p->end === ServicePeriod::OPEN && !$this->openEnd) {
                $gaps[] = $gap(ServicePeriodGap::OPEN_END);
            }

            if ($i >= $this->perLine) {
                $gaps[] = $gap(ServicePeriodGap::SEVERAL);
            }
        }

        return $gaps;
    }
}
