<?php

namespace Elcreator\aFina\Documents\Issuers;

use Elcreator\aFina\Delivery\DeliveryOutcome;
use Elcreator\aFina\Delivery\Subject;

/**
 * The answer to a package that is about to issue a document (DocumentIssuers::claim()): the order is yours, another
 * service's, or nobody's yet.
 */
final readonly class IssuerDecision
{
    public const MINE = 'mine';
    public const OTHER = 'other';
    public const UNRESOLVED = 'unresolved';

    /** The owner of an order an operator decided no service issues for. */
    public const NOBODY = 'nobody';

    /** The `skipped` value in the receipt of a delivery another service's order ended. */
    public const SKIPPED = 'other_issuer';

    /** The `rule` of an order its owner has to issue for by law (IssuerAnswer::required()). */
    public const REQUIRED = 'required';

    // Why an order is unresolved: park codes, review codes and the code column.
    public const NOT_CHOSEN = 'ISSUER_NOT_CHOSEN';
    public const RULES_INVALID = 'ISSUER_RULES_INVALID';
    public const NO_RULE = 'ISSUER_NO_RULE';
    public const NO_COUNTRY = 'ISSUER_NO_COUNTRY';
    /** Every order needs the payer's complete address, and this one lacks a part other than the country. */
    public const NO_ADDRESS = 'ISSUER_NO_ADDRESS';
    public const FACT_MISSING = 'ISSUER_FACT_MISSING';
    public const UNCLEAR = 'ISSUER_UNCLEAR';
    /** Several services have to issue by law. */
    public const SEVERAL_REQUIRED = 'ISSUER_SEVERAL_REQUIRED';
    /** A service may have to issue by law, but cannot tell. */
    public const MAY_BE_REQUIRED = 'ISSUER_MAY_BE_REQUIRED';
    public const NOT_CONNECTED = 'ISSUER_NOT_CONNECTED';
    public const CHECK_FAILED = 'ISSUER_CHECK_FAILED';
    public const CONFLICT = 'ISSUER_CONFLICT';
    /** A planned change of the rules was due before the order and is not applied: it waits for a person. */
    public const RULES_PLAN_OPEN = 'ISSUER_RULES_PLAN_OPEN';
    /** The version of the rules that decides the order cannot be read back. */
    public const RULES_GONE = 'ISSUER_RULES_GONE';
    /** No service of the environment issues documents, the asking one included: not a review. */
    public const NONE = 'ISSUER_NONE';
    /** The aFina migrations have not run yet: not a review. */
    public const NOT_READY = 'ISSUER_NOT_READY';

    /**
     * @param string $provider who asked
     * @param string $owner the service that issues the order's documents, NOBODY, or '' while unresolved
     * @param string $connectionId the connection recorded at the owner's first claim, '' when none was
     * @param string $rule `only`, `rule:N` (from 1), `required` (by law), `document` (it already had one) or `operator`
     * @param string $code one of the ISSUER_* codes while unresolved, else ''
     * @param string $message for the operator, with the duty of a `required` order; no customer data
     * @param ?int $rulesRevision the version of the rules (settings history) the decision was made by; 0: the
     *        environment had no rules; null when the rules did not decide it or the version is not known
     */
    public function __construct(
        public string $status,
        public OrderIdentity $order,
        public string $provider,
        public string $owner,
        public string $connectionId,
        public string $rule,
        public ?string $country,
        public string $code,
        public string $message,
        public ?int $rulesRevision = null,
    ) {
    }

    public function isMine(): bool
    {
        return $this->status === self::MINE;
    }

    /**
     * What a subscriber returns instead of issuing; null when the order is the package's own. Another service's order
     * ends the delivery, an undecided one parks it until the order, the rules, the services or an operator's decision
     * change.
     */
    public function outcome(): ?DeliveryOutcome
    {
        return match ($this->status) {
            self::MINE => null,
            self::OTHER => DeliveryOutcome::succeeded(['skipped' => self::SKIPPED, 'issuer' => $this->owner]),
            default => DeliveryOutcome::park($this->code, $this->message, $this->wakeOn(), remedy: 'aFina::global.remedy_' . strtolower($this->code)),
        };
    }

    /**
     * The subjects whose change may decide it, for a package that parks with a wait of its own.
     *
     * @return list<array{source: string, entity_type: string, entity_id: string}>
     */
    public function wakeOn(): array
    {
        return array_map(static fn (Subject $s) => $s->toArray(),
            [$this->order->subject(), $this->order->issuerSubject(), DocumentIssuers::rulesSubject($this->order->environment)]);
    }
}
