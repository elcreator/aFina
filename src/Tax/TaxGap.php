<?php

namespace Elcreator\aFina\Tax;

/** One tax a connector cannot pass on as it is, and why. Nothing about it was replaced or left out. */
final readonly class TaxGap
{
    /** A fact the connector needs is unknown: `fact` names it. */
    public const FACT_UNKNOWN = 'TAX_FACT_UNKNOWN';
    public const CATEGORY = 'TAX_CATEGORY_UNSUPPORTED';
    public const DIRECTION = 'TAX_DIRECTION_UNSUPPORTED';
    public const JURISDICTION = 'TAX_JURISDICTION_UNSUPPORTED';
    /** More taxes on one line than the target system takes. */
    public const STACKED = 'TAX_STACKED_UNSUPPORTED';
    /** One tax is in the price and another on top of it. */
    public const MIXED_INCLUSION = 'TAX_INCLUSION_MIXED';
    /** Supported, but no mapping names its counterpart. */
    public const UNMAPPED = 'TAX_UNMAPPED';
    public const CODES = [self::FACT_UNKNOWN, self::CATEGORY, self::DIRECTION, self::JURISDICTION, self::STACKED, self::MIXED_INCLUSION, self::UNMAPPED];

    /**
     * @param int $index position of the component in the list given
     * @param string $manualRoute how a person completes it: a translation key of the package or plain text
     */
    public function __construct(
        public string $code,
        public int $index,
        public TaxComponent $component,
        public string $manualRoute,
        public ?string $fact = null,
    ) {
    }

    /** For the operator; without the exemption, which may hold free text. */
    public function message(): string
    {
        $c = $this->component;
        $what = 'Tax ' . ($this->index + 1) . ' (' . implode(', ', array_filter([
            $c->category,
            $c->rate === null ? 'rate unknown' : ($c->rate === TaxComponent::NO_RATE ? 'no rate' : $c->rate . ' %'),
            $c->jurisdiction ?? 'jurisdiction unknown',
            $c->amount === null ? 'amount unknown' : $c->amount->toDecimalString() . ' ' . $c->amount->currency,
            $c->sourceCode === null ? null : 'code ' . $c->sourceCode,
        ], static fn (?string $v) => $v !== null)) . ')';

        return $what . ' ' . match ($this->code) {
            self::FACT_UNKNOWN => "cannot be passed on: its {$this->fact} is unknown.",
            self::CATEGORY => "cannot be passed on: the category {$c->category} is not supported.",
            self::DIRECTION => "cannot be passed on: a tax that is {$c->direction} is not supported.",
            self::JURISDICTION => "cannot be passed on: the jurisdiction {$c->jurisdiction} is not supported.",
            self::STACKED => 'cannot be passed on: the line has more taxes than the target takes.',
            self::MIXED_INCLUSION => 'cannot be passed on: the line has taxes inside the price and on top of it.',
            default => 'has no mapping.',
        };
    }
}
