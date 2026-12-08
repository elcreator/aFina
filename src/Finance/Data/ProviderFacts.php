<?php

namespace Elcreator\aFina\Finance\Data;

/**
 * What normalize() found in one verified notification; empty for event types Finance ignores. Money facts
 * are in $facts; subscription states a recurring provider reported are in $subscriptions.
 */
final readonly class ProviderFacts
{
    /** @var list<ProviderFact> */
    public array $facts;

    /** @var list<SubscriptionState> */
    public array $subscriptions;

    public function __construct(ProviderFact|SubscriptionState ...$facts)
    {
        $this->facts = array_values(array_filter($facts, static fn ($fact) => $fact instanceof ProviderFact));
        $this->subscriptions = array_values(array_filter($facts, static fn ($fact) => $fact instanceof SubscriptionState));
    }

    public static function none(): self
    {
        return new self();
    }

    public function isEmpty(): bool
    {
        return $this->facts === [] && $this->subscriptions === [];
    }
}
