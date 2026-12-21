<?php

namespace Elcreator\aFina\Documents\Issuers;

/** The rules for who issues invoices that decide one order, and their version in the settings history. */
final readonly class IssuerRuleVersion
{
    /** In force at the order's time. */
    public const IN_FORCE = 'in_force';
    /** The order is older than the history: the first recorded version is taken, what counted then is not known. */
    public const ASSUMED = 'assumed';
    /** The rules of now, for an order that waits for a decision or a page. */
    public const CURRENT = 'current';

    /**
     * @param ?int $revision the version in the history; 0 when the environment never had rules, null when not known
     *                       (the history tables are missing, or the history is behind the rules for a page)
     * @param mixed $setting as IssuerRules::fromConfig() reads it; null while $review is set
     * @param ?string $review IssuerDecision::RULES_PLAN_OPEN or RULES_GONE: the order waits for a person
     */
    public function __construct(public ?int $revision, public mixed $setting, public string $basis = self::CURRENT, public ?string $review = null)
    {
    }
}
