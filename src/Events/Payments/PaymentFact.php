<?php

namespace Elcreator\aFina\Events\Payments;

use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFina\Events\Money;

/**
 * Typed payload of a payment event (contract v1, see PaymentContract). Read one with fromEvent()
 * or fromPayload(); build one for publishing through PaymentEvents.
 *
 * A strict read refuses a payload that breaks the contract. A lenient read never throws: it is for
 * history stored before the contract and for minimised views that lack members. Missing members
 * get neutral defaults (an absent environment is live, as the fan-out treats it), unreadable list
 * items are skipped, members the type does not define are kept in `extras` under their own name, and
 * every problem is listed in `violations`.
 */
final readonly class PaymentFact
{
    /** Members with a typed property; every other member of the type is in `details`. */
    public const TYPED = ['amount_minor', 'currency', 'ledger_kind', 'provider', 'provider_ref', 'environment', 'allocations', 'fees',
        'method_code', 'refund_of', 'lines', 'backfill', 'extras', 'fact_id'];

    /**
     * @param list<PaymentAllocation> $allocations empty for money that pays no order, e.g. a donation
     * @param list<PaymentFee> $fees empty when the provider reported none
     * @param PaymentReference|null $refundOf a refund's capture
     * @param list<PaymentLine> $lines order lines a refund returns money for
     * @param array<string, mixed> $extras source-specific data; consumers rely on it only for a source they know
     * @param string|null $factId the canonical fact id of this money movement
     * @param array<string, mixed> $details the type's other members, keyed as in the payload, e.g. `payment_id`,
     *        `captured_at`, `refund_id`, `reason` or `status`
     * @param list<string> $violations JSON Pointers a lenient read found broken; empty otherwise
     */
    public function __construct(
        public string $type,
        public int $amountMinor,
        public string $currency,
        public string $ledgerKind,
        public string $provider,
        public ?string $providerRef,
        public string $environment,
        public array $allocations = [],
        public array $fees = [],
        public ?string $methodCode = null,
        public ?PaymentReference $refundOf = null,
        public array $lines = [],
        public bool $backfill = false,
        public array $extras = [],
        public ?string $factId = null,
        public array $details = [],
        public array $violations = [],
    ) {
        if (!PaymentContract::applies($type)) {
            throw new \InvalidArgumentException("$type is not a payment event type.");
        }

        if (array_intersect(array_keys($details), self::TYPED) !== []) {
            throw new \InvalidArgumentException('Typed members are passed as arguments, not in details.');
        }
    }

    public static function fromEvent(IntegrationEvent $event, bool $lenient = false): self
    {
        return self::fromPayload($event->event_type, $event->payload, $lenient);
    }

    /** @param array<string, mixed>|\stdClass $payload */
    public static function fromPayload(string $type, array|\stdClass $payload, bool $lenient = false): self
    {
        $errors = PaymentContract::errors($type, $payload);

        if ($errors !== [] && !$lenient) {
            throw PaymentContract::exception($type, $errors);
        }

        if (!PaymentContract::applies($type)) {
            throw new \InvalidArgumentException("$type is not a payment event type.");
        }

        $p = PaymentContract::object($payload) ?? [];
        $members = PaymentContract::MEMBERS[$type];
        $extras = PaymentContract::object($p['extras'] ?? null) ?? [];
        $details = [];

        foreach ($p as $key => $value) {
            $key = (string) $key;

            if (!in_array($key, $members, true) || ($key === 'extras' && PaymentContract::object($value) === null)) {
                // A member the type does not define, or an extras that is no object: kept, under its own name.
                $extras[$key] ??= $value;
            } elseif (!in_array($key, self::TYPED, true)) {
                $details[$key] = $value;
            }
        }

        $string = static fn (string $k): ?string => is_string($p[$k] ?? null) ? $p[$k] : (is_int($p[$k] ?? null) ? (string) $p[$k] : null);
        $refundOf = isset($p['refund_of']) && PaymentContract::referenceErrors($p['refund_of']) === [] ? PaymentReference::fromArray($p['refund_of']) : null;

        return new self(
            $type,
            is_int($p['amount_minor'] ?? null) ? $p['amount_minor'] : 0,
            $string('currency') ?? '',
            $string('ledger_kind') ?? '',
            $string('provider') ?? '',
            $string('provider_ref'),
            $string('environment') ?? 'live',
            self::items($p['allocations'] ?? null, PaymentContract::allocationErrors(...), PaymentAllocation::fromArray(...)),
            self::items($p['fees'] ?? null, PaymentContract::feeErrors(...), PaymentFee::fromArray(...)),
            $string('method_code'),
            $refundOf,
            self::items($p['lines'] ?? null, PaymentContract::lineErrors(...), PaymentLine::fromArray(...)),
            ($p['backfill'] ?? null) === true,
            $extras,
            $string('fact_id'),
            $details,
            array_keys($errors),
        );
    }

    public function money(): Money
    {
        return new Money($this->amountMinor, $this->currency);
    }

    /** Net fee cost in one currency, e.g. the payment's: charged minus returned, negative when more came back. */
    public function feesIn(string $currency): int
    {
        return $this->chargedFeesIn($currency) - $this->returnedFeesIn($currency);
    }

    /** Sum of the fees the provider charged in one currency. */
    public function chargedFeesIn(string $currency): int
    {
        return $this->sumFees($currency, PaymentFee::CHARGED);
    }

    /** Sum of the fees the provider gave back in one currency, as a positive amount. */
    public function returnedFeesIn(string $currency): int
    {
        return $this->sumFees($currency, PaymentFee::RETURNED);
    }

    /** @return array<string, mixed> the payload, members in contract order */
    public function toPayload(): array
    {
        $values = [
            'amount_minor' => $this->amountMinor,
            'currency' => $this->currency,
            'ledger_kind' => $this->ledgerKind,
            'provider' => $this->provider,
            'provider_ref' => $this->providerRef,
            'environment' => $this->environment,
            'allocations' => array_map(static fn (PaymentAllocation $a) => $a->toArray(), $this->allocations),
            'fees' => array_map(static fn (PaymentFee $f) => $f->toArray(), $this->fees),
        ];

        $optional = [
            'method_code' => $this->methodCode,
            'fact_id' => $this->factId,
            'refund_of' => $this->refundOf?->toArray(),
            'lines' => $this->type === PaymentContract::REFUNDED || $this->lines !== []
                ? array_map(static fn (PaymentLine $l) => $l->toArray(), $this->lines) : null,
            'backfill' => $this->backfill ? true : null,
            'extras' => $this->extras === [] ? null : $this->extras,
        ];

        $values += array_filter($optional, static fn ($v) => $v !== null) + $this->details;
        $payload = [];

        foreach (PaymentContract::MEMBERS[$this->type] as $member) {
            if (array_key_exists($member, $values)) {
                $payload[$member] = $values[$member];
                unset($values[$member]);
            }
        }

        // Anything left breaks the contract and is kept so that validation names it.
        return $payload + $values;
    }

    /** @return array<string, string> what breaks the contract, see PaymentContract::errors() */
    public function errors(): array
    {
        return PaymentContract::errors($this->type, $this->toPayload());
    }

    private function sumFees(string $currency, string $direction): int
    {
        return array_sum(array_map(static fn (PaymentFee $f) => $f->money->currency === $currency && $f->direction === $direction
            ? $f->money->amount_minor : 0, $this->fees));
    }

    /**
     * @template T
     * @param \Closure(mixed): array<string, string> $check
     * @param \Closure(mixed): T $make
     * @return list<T>
     */
    private static function items(mixed $list, \Closure $check, \Closure $make): array
    {
        $out = [];

        foreach (is_array($list) && array_is_list($list) ? $list : [] as $item) {
            if ($check($item) === []) {
                $out[] = $make($item);
            }
        }

        return $out;
    }
}
