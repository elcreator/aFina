<?php

namespace Elcreator\aFina\Tax;

/**
 * Which tax combinations a connector can pass on, declared by the connector itself, and the route for those it cannot.
 * It describes the connector and says nothing about what a law asks for.
 */
final readonly class TaxSupport
{
    /** The facts of a TaxComponent that can be required; category and direction always are. */
    public const FACTS = ['jurisdiction', 'basis', 'rate', 'amount', 'included'];

    /**
     * @param string $manualRoute how a person completes what is not supported: a translation key of the package
     *        (`package::file.key`) or plain text, up to 500 bytes, as for DeliveryOutcome::permanent()
     * @param list<string> $categories TaxComponent::CATEGORIES values it maps, without UNKNOWN
     * @param bool $withheld whether it passes on withheld taxes
     * @param int $perLine how many added taxes a line may have; as many withheld ones
     * @param list<string>|null $jurisdictions countries or subdivisions it maps, CA covers CA-BC; null when the jurisdiction does not matter to it
     * @param bool $mixedInclusion whether a line may have taxes inside its price and on top of it
     * @param list<string> $requires FACTS that must be known
     */
    public function __construct(
        public string $manualRoute,
        public array $categories,
        public bool $withheld = false,
        public int $perLine = 1,
        public ?array $jurisdictions = null,
        public bool $mixedInclusion = false,
        public array $requires = ['rate', 'amount', 'included'],
    ) {
        $errors = array_keys(array_filter([
            'manualRoute says how a person completes it, in up to 500 bytes' => trim($manualRoute) === '' || strlen($manualRoute) > 500,
            'categories are known TaxComponent categories' => $categories === []
                || array_diff($categories, array_diff(TaxComponent::CATEGORIES, [TaxComponent::UNKNOWN])) !== [],
            'perLine is 1 or more' => $perLine < 1,
            'jurisdictions are ISO 3166 codes' => array_filter($jurisdictions ?? [], static fn ($j) => !is_string($j) || preg_match(TaxComponent::JURISDICTION, $j) !== 1) !== [],
            'requires names ' . implode(', ', self::FACTS) => array_diff($requires, self::FACTS) !== [],
        ]));

        if ($errors !== []) {
            throw new \InvalidArgumentException('Invalid tax support: ' . implode('; ', $errors) . '.');
        }
    }

    /**
     * What stands in the way of passing on the taxes of one line; empty when nothing does.
     *
     * @param list<TaxComponent> $components
     * @return list<TaxGap>
     */
    public function gaps(array $components): array
    {
        TaxComponent::assertList($components);
        $gaps = [];
        $count = [TaxComponent::ADDED => 0, TaxComponent::WITHHELD => 0];
        $places = [];

        foreach ($components as $i => $c) {
            $gap = fn (string $code, ?string $fact = null) => new TaxGap($code, $i, $c, $this->manualRoute, $fact);
            $needed = ['category', 'direction', ...$this->requires, ...($this->jurisdictions === null ? [] : ['jurisdiction'])];

            foreach (array_intersect($c->unknowns(), $needed) as $fact) {
                // Nobody needs to know whether a tax of zero is in the price.
                if ($fact !== 'included' || $c->amount?->amount_minor !== 0) {
                    $gaps[] = $gap(TaxGap::FACT_UNKNOWN, $fact);
                }
            }

            if ($c->category !== TaxComponent::UNKNOWN && !in_array($c->category, $this->categories, true)) {
                $gaps[] = $gap(TaxGap::CATEGORY);
            }

            if ($c->direction === TaxComponent::WITHHELD && !$this->withheld) {
                $gaps[] = $gap(TaxGap::DIRECTION);
            }

            if ($this->jurisdictions !== null && $c->jurisdiction !== null
                && array_intersect([$c->jurisdiction, substr($c->jurisdiction, 0, 2)], $this->jurisdictions) === []) {
                $gaps[] = $gap(TaxGap::JURISDICTION);
            }

            if (isset($count[$c->direction]) && ++$count[$c->direction] > $this->perLine) {
                $gaps[] = $gap(TaxGap::STACKED);
            }

            if ($c->direction === TaxComponent::ADDED && $c->included !== null && $c->amount?->amount_minor !== 0) {
                $places[(int) $c->included] = true;

                if (count($places) > 1 && !$this->mixedInclusion) {
                    $gaps[] = $gap(TaxGap::MIXED_INCLUSION);
                }
            }
        }

        return $gaps;
    }

    /**
     * Maps every component of one line by itself. Each ends as a target or as a gap: none is merged, left out or
     * replaced by zero. Send the line only when the result is complete().
     *
     * @param list<TaxComponent> $components
     * @param callable(TaxComponent): mixed $target the counterpart in the target system; null when no mapping gives one
     */
    public function map(array $components, callable $target): TaxMapping
    {
        $gaps = $this->gaps($components);
        $blocked = array_flip(array_map(static fn (TaxGap $g) => $g->index, $gaps));
        $targets = [];

        foreach ($components as $i => $c) {
            $found = isset($blocked[$i]) ? null : $target($c);

            if ($found !== null) {
                $targets[$i] = $found;
            } elseif (!isset($blocked[$i])) {
                $gaps[] = new TaxGap(TaxGap::UNMAPPED, $i, $c, $this->manualRoute);
            }
        }

        return new TaxMapping($targets, $gaps);
    }
}
