<?php

namespace Elcreator\aFina\Fx;

use Elcreator\aFina\Delivery\Subject;
use Elcreator\aFina\Documents\DocumentChange;
use Elcreator\aFina\Documents\DocumentDates;
use Elcreator\aFina\Events\CurrencyTable;
use Elcreator\aFina\Events\EventValidator;
use Elcreator\aFina\Events\Jcs;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Events\Payments\PaymentFee;
use Elcreator\aFina\Events\Timestamp;

/**
 * What a package reports to FxRegistry::record(): how one accounting event was valued in another currency, for one
 * purpose. An invoice with its own tax rate is two entries (DOCUMENT and TAX), its payment and the provider's payout
 * are two more. Everything the source did not say stays null, which means unknown: an empty fee list says
 * "no fees", null says "nobody told".
 */
final readonly class FxEntry
{
    /** The accounting value of a document. */
    public const DOCUMENT = 'document';
    /** Its VAT in the tax-reporting currency. */
    public const TAX = 'tax';
    /** Money received from or paid to the customer. */
    public const PAYMENT = 'payment';
    /** The provider's conversion or payout. */
    public const SETTLEMENT = 'settlement';
    /** A credit note or other correction; it keeps the rate of what it corrects. */
    public const CORRECTION = 'correction';
    public const PURPOSES = [self::DOCUMENT, self::TAX, self::PAYMENT, self::SETTLEMENT, self::CORRECTION];

    public const IN = 'in';
    public const OUT = 'out';

    /** The accounting system posts the exchange difference itself: nobody else may. */
    public const BY_ERP = 'erp';
    /** The connector posts it. */
    public const BY_CONNECTOR = 'connector';

    public string $connectionId;
    public ?string $asOf;
    /** @var list<Subject> */
    public array $orders;

    /**
     * @param string $provider the reporting system, such as zoho or stripe
     * @param string $eventKey its stable key of the event, such as `invoice:4711`; a retry uses the same one
     * @param Money $original the amount in the event's own currency, more than zero
     * @param string $currency the currency it was valued in: the ledger's, or the tax office's for TAX
     * @param Money|null $value the value the source booked, before fees; null when it told none
     * @param ExchangeRate|null $rate the rate it applied; null when it told none
     * @param bool $rateRequired a value without its rate is not enough, such as for a tax report
     * @param string|null $date the calendar date of the event, shown to whoever has to find the rate
     * @param string|null $settles id of the entry this PAYMENT or SETTLEMENT settles, fully or in part
     * @param Money|null $applied how much of that entry's original amount; needed when the currencies differ
     * @param string $direction IN, or OUT for money paid out such as a refund
     * @param string|null $corrects id of the entry a CORRECTION corrects
     * @param list<PaymentFee>|null $fees in $currency
     * @param Money|null $rounding a difference between value and rate the source declares as rounding
     * @param Money|null $net what arrived after fees; for OUT what left with them
     * @param Money|null $difference the realized difference the source calculated: a gain is positive, a loss negative
     * @param string|null $differenceBy BY_ERP or BY_CONNECTOR; null when not known, and then nothing may be posted
     * @param list<Subject> $orders whose parked deliveries an operator's decision wakes
     * @param \DateTimeInterface|string|null $asOf the source's time of this state, to order two reports
     */
    public function __construct(
        public string $provider,
        public string $environment,
        public string $purpose,
        public string $eventKey,
        public Money $original,
        public string $currency,
        public ?Money $value = null,
        public ?ExchangeRate $rate = null,
        ?string $connectionId = null,
        public bool $rateRequired = false,
        public ?string $date = null,
        public ?string $settles = null,
        public ?Money $applied = null,
        public string $direction = self::IN,
        public ?string $corrects = null,
        public ?array $fees = null,
        public ?Money $rounding = null,
        public ?Money $net = null,
        public ?Money $difference = null,
        public ?string $differenceBy = null,
        public ?string $documentId = null,
        public ?string $paymentId = null,
        array $orders = [],
        \DateTimeInterface|string|null $asOf = null,
    ) {
        $this->connectionId = $connectionId ?? '';
        $this->asOf = $asOf instanceof \DateTimeInterface ? Timestamp::format($asOf) : $asOf;
        $unique = [];

        foreach ($orders as $order) {
            if (!$order instanceof Subject) {
                throw new \InvalidArgumentException('Invalid exchange-rate entry: orders are Subject objects.');
            }

            $unique[$order->key()] = $order;
        }

        $this->orders = array_values($unique);
        $settling = $purpose === self::PAYMENT || $purpose === self::SETTLEMENT;
        $same = $original->currency === $currency;
        $errors = [];
        $check = static function (bool $ok, string $error) use (&$errors): void {
            if (!$ok) {
                $errors[] = $error;
            }
        };

        $check(preg_match(DocumentChange::PROVIDER, $provider) === 1, 'provider is a lowercase id');
        $check(in_array($environment, ['live', 'test'], true), 'environment is live or test');
        $check(in_array($purpose, self::PURPOSES, true), 'purpose is one of ' . implode(', ', self::PURPOSES));
        $check(EventValidator::boundedString($eventKey, 1, 191), 'eventKey is 1 to 191 characters');
        $check(strlen($this->connectionId) <= 64, 'connectionId is at most 64 characters');
        $check(CurrencyTable::exponent($currency) !== null, 'currency is an ISO 4217 code');
        $check($original->amount_minor > 0, 'original is more than zero; a refund is told by its direction, a credit note by its purpose');
        $check($value === null || $value->amount_minor >= 0, 'value is not negative');

        foreach (['value' => $value, 'rounding' => $rounding, 'net' => $net, 'difference' => $difference] as $name => $money) {
            $check($money === null || $money->currency === $currency, "{$name} is in {$currency}");
        }

        $check($rate === null || (!$same && $rate->converts($original->currency, $currency)), "rate converts {$original->currency} to {$currency}");
        $check(!$same || $value === null || $value->amount_minor === $original->amount_minor, 'an amount already in the target currency is its own value');
        $check($date === null || DocumentDates::date($date), 'date is a calendar date Y-m-d');
        $check(in_array($direction, [self::IN, self::OUT], true), 'direction is in or out');
        $check($differenceBy === null || in_array($differenceBy, [self::BY_ERP, self::BY_CONNECTOR], true), 'differenceBy is erp or connector');
        $check($settling || ($settles === null && $applied === null && $direction === self::IN && $fees === null && $net === null && $difference === null),
            'settles, applied, direction, fees, net and difference belong to a payment or settlement');
        $check($settles === null || EventValidator::boundedString($settles, 1, 36), 'settles is an entry id');
        $check($applied === null || $applied->amount_minor > 0, 'applied is more than zero');
        $check(($purpose === self::CORRECTION) === ($corrects !== null), 'a correction names the entry it corrects, nothing else does');
        $check($documentId === null || EventValidator::boundedString($documentId, 1, 36), 'documentId is an aFina document id');
        $check($paymentId === null || EventValidator::boundedString($paymentId, 1, 191), 'paymentId is 1 to 191 characters');
        $check($this->asOf === null || Timestamp::parse($this->asOf) !== null, 'asOf is an RFC 3339 UTC time with milliseconds');

        foreach ($fees ?? [] as $fee) {
            $check($fee instanceof PaymentFee && $fee->money->currency === $currency, "fees are PaymentFee objects in {$currency}");
        }

        if ($errors !== []) {
            throw new \InvalidArgumentException('Invalid exchange-rate entry: ' . implode('; ', $errors) . '.');
        }
    }

    /**
     * What the source reported, unknown members left out. Identity, links and the report time are not part of it.
     *
     * @return array<string, mixed>
     */
    public function content(): array
    {
        $fees = $this->fees === null ? null : array_map(static fn (PaymentFee $f) => $f->toArray(), $this->fees);

        // Two reads of one payout may list its fees in another order.
        if ($fees !== null) {
            usort($fees, static fn (array $a, array $b) => strcmp(Jcs::encode($a), Jcs::encode($b)));
        }

        return DocumentChange::normalise([
            'original' => $this->original->toArray(),
            'currency' => $this->currency,
            'value' => $this->value?->toArray(),
            'rate' => $this->rate?->toArray(),
            'rate_required' => $this->rateRequired ?: null,
            'date' => $this->date,
            'applied' => $this->applied?->toArray(),
            'direction' => $this->direction,
            'fees' => $fees,
            'rounding' => $this->rounding?->toArray(),
            'net' => $this->net?->toArray(),
            'difference' => $this->difference?->toArray(),
            'difference_by' => $this->differenceBy,
        ]);
    }

    public function contentHash(): string
    {
        return Jcs::hash($this->content());
    }
}
