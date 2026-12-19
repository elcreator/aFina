<?php

namespace Elcreator\aFina\Fx;

use Elcreator\aFina\Delivery\Subject;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Events\Payments\PaymentFee;

/**
 * A recorded entry with the content of one revision, as FxRegistry and FxQueries return it. Null is unknown, never zero.
 * Act on it only when ready(): an entry under review, or one the accountant handles elsewhere, is not for posting.
 */
final readonly class FxRecord
{
    public const CURRENT = 'current';
    public const PROPOSED = 'proposed';
    public const SUPERSEDED = 'superseded';
    public const REJECTED = 'rejected';

    /** Reported by the package. */
    public const REPORTED = 'reported';
    /** Approved by an operator. */
    public const OPERATOR = 'operator';
    /** Taken over from the entry it corrects. */
    public const CORRECTED = 'corrected';

    /** The operator's decision that the accountant settles the matter outside aFina. */
    public const EXTERNAL = 'external';

    /**
     * @param string|null $rateOrigin REPORTED, OPERATOR or CORRECTED
     * @param string|null $reviewCode of the open review
     * @param string|null $decision the operator's decision that still applies: `explain` or EXTERNAL
     * @param list<PaymentFee>|null $fees
     * @param list<Subject> $orders
     */
    public function __construct(
        public string $id,
        public string $provider,
        public string $connectionId,
        public string $environment,
        public string $purpose,
        public string $eventKey,
        public int $revision,
        public string $status,
        public string $origin,
        public Money $original,
        public string $currency,
        public ?Money $value,
        public ?ExchangeRate $rate,
        public ?string $rateOrigin,
        public bool $rateRequired,
        public ?string $date,
        public ?string $settles,
        public Money $applied,
        public string $direction,
        public ?string $corrects,
        public ?array $fees,
        public ?Money $rounding,
        public ?Money $net,
        public ?Money $difference,
        public ?string $differenceBy,
        public ?string $documentId,
        public ?string $paymentId,
        public array $orders,
        public ?string $reviewCode,
        public ?string $decision,
        public ?string $actor,
        public ?string $reason,
    ) {
    }

    /** The value in `currency`: as reported, else converted with the rate, else null for unknown. */
    public function valued(): ?Money
    {
        if ($this->original->currency === $this->currency) {
            return $this->original;
        }

        return $this->value ?? $this->rate?->convert($this->original);
    }

    /** Whether valued() is aFina's own conversion and not a figure of the source. */
    public function computed(): bool
    {
        return $this->value === null && $this->original->currency !== $this->currency && $this->rate !== null;
    }

    public function rateMissing(): bool
    {
        return $this->original->currency !== $this->currency && $this->rate === null && ($this->value === null || $this->rateRequired);
    }

    /**
     * The direction of the money that settles this entry; the other one takes a settlement back.
     *
     * @internal
     */
    public function settledBy(): string
    {
        return $this->purpose === FxEntry::CORRECTION ? FxEntry::OUT : $this->direction;
    }

    /** Whether the value is known, nobody has to look at it first and the accountant did not take it over. */
    public function ready(): bool
    {
        return $this->reviewCode === null && $this->decision !== self::EXTERNAL && $this->valued() !== null;
    }
}
