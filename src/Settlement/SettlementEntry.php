<?php

namespace Elcreator\aFina\Settlement;

use Elcreator\aFina\Documents\DocumentChange;
use Elcreator\aFina\Documents\DocumentDates;
use Elcreator\aFina\Events\EventValidator;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Events\Payments\PaymentFee;
use Elcreator\aFina\Events\Timestamp;
use Elcreator\aFina\Fx\ExchangeRate;
use Elcreator\aFina\Reconciliation\Unavailable;

/**
 * One movement of one balance, as the provider reports it: a charge, a refund, a fee, a payout. Amounts are signed:
 * money into the balance is positive, money out of it negative.
 *
 * What the provider did not say is unknown, never zero: fees are an Unavailable unless it told them, and `[]` says
 * that there are none.
 */
final readonly class SettlementEntry
{
    public const CHARGE = 'charge';
    public const REFUND = 'refund';
    /** A charge that failed after it was booked, such as a bank debit returned unpaid: the money left the balance again. */
    public const CHARGE_FAILURE = 'charge_failure';
    /** A refund that failed or was canceled: the money is back. */
    public const REFUND_REVERSAL = 'refund_reversal';
    /** Money taken back by the payer's bank or the provider: a dispute or chargeback. */
    public const DISPUTE = 'dispute';
    public const DISPUTE_REVERSAL = 'dispute_reversal';
    /** A fee booked by itself, or one given back; a fee inside another movement is one of its `fees`. */
    public const FEE = 'fee';
    public const RESERVE_HOLD = 'reserve_hold';
    public const RESERVE_RELEASE = 'reserve_release';
    /** One side of a conversion; `transfer` names both. */
    public const CONVERSION = 'conversion';
    public const PAYOUT = 'payout';
    /** A payout that failed or was canceled: the money is back. */
    public const PAYOUT_REVERSAL = 'payout_reversal';
    /** Money the merchant paid in. */
    public const TOPUP = 'topup';
    public const ADJUSTMENT = 'adjustment';
    /** Counted, and named by `providerType` only: the accountant has to say what it is. */
    public const OTHER = 'other';

    /** Kind => the sign its amount has, 0 for either. A payout is negative unless the provider collects a debt. */
    private const SIGN = [self::CHARGE => 1, self::REFUND => -1, self::CHARGE_FAILURE => -1, self::REFUND_REVERSAL => 1, self::DISPUTE => -1, self::DISPUTE_REVERSAL => 1, self::FEE => 0,
        self::RESERVE_HOLD => 0, self::RESERVE_RELEASE => 0, self::CONVERSION => 0, self::PAYOUT => 0, self::PAYOUT_REVERSAL => 0, self::TOPUP => 0,
        self::ADJUSTMENT => 0, self::OTHER => 0];

    /** The balance money is paid out of, unless the provider has several. */
    public const MAIN = 'main';

    private const REFERENCE = '/^[A-Za-z0-9._:\/-]{1,191}$/D';

    public string $postedAt;

    /**
     * @param string $sourceId the provider's id of this movement, used for no other movement of the account; where the provider
     *        uses one id twice, the connector adds what tells them apart
     * @param string $kind one of the constants
     * @param Money $amount gross and signed, in the currency of the balance; a movement whose amount cannot be read makes
     *        its page incomplete
     * @param \DateTimeInterface|string $postedAt the moment it moved the balance: the period it belongs to
     * @param list<PaymentFee>|Unavailable $fees inside this movement, in its currency; `[]` only when there are none
     * @param Money|null $net what the balance moved by, when the provider says so
     * @param string $balance a lowercase code of the balance, for a provider that has several, such as a reserve
     * @param string|null $date the calendar date of the event itself, when it is another thing than the posting
     * @param string|null $availableOn the calendar date the money can be paid out
     * @param Money|null $original the signed amount the customer paid or got, when its currency is another one
     * @param ExchangeRate|null $rate what the provider converted $original with, as quoted; without $original one side of
     *        its pair is the currency of the balance. A number whose other currency the provider did not name is no rate:
     *        leave it null and give the number as $conversionNumber
     * @param string|Unavailable|null $payout id of the payout that carried it to the bank, null when the provider says none
     *        did yet; for a PAYOUT its own id; for a PAYOUT_REVERSAL the later payout, not the failed one
     * @param bool|null $itemized for a PAYOUT: true when every movement it carried is reported with its id
     * @param string|null $transfer a key both sides of a conversion, or of a move between two balances, have
     * @param string|null $reverses sourceId of the movement it takes back, fully or in part
     * @param array<string, string> $references ids by what they name, such as `charge`, `refund`, `dispute`, `payment`; never names or addresses
     * @param string|null $providerType the provider's own code of the movement
     * @param ConversionNumber|null $conversionNumber the number the provider gave for the conversion, as it wrote it, with or
     *        without $rate and $original; it is kept and shown, never calculated with
     */
    public function __construct(
        public string $sourceId,
        public string $kind,
        public Money $amount,
        \DateTimeInterface|string $postedAt,
        public array|Unavailable $fees = new Unavailable(),
        public ?Money $net = null,
        public string $balance = self::MAIN,
        public ?string $date = null,
        public ?string $availableOn = null,
        public ?Money $original = null,
        public ?ExchangeRate $rate = null,
        public string|Unavailable|null $payout = new Unavailable(),
        public ?bool $itemized = null,
        public ?string $transfer = null,
        public ?string $reverses = null,
        public array $references = [],
        public ?string $providerType = null,
        public ?ConversionNumber $conversionNumber = null,
    ) {
        $this->postedAt = $postedAt instanceof \DateTimeInterface ? Timestamp::format($postedAt) : $postedAt;
        $currency = $amount->currency;
        $id = static fn (?string $value): bool => $value === null || EventValidator::boundedString($value, 1, 191);
        $errors = array_keys(array_filter([
            'sourceId is 1 to 191 characters' => !$id($sourceId) || $sourceId === '',
            'kind is one of the constants' => !isset(self::SIGN[$kind]),
            "the amount of a {$kind} has the other sign" => (self::SIGN[$kind] ?? 0) * $amount->amount_minor < 0,
            'postedAt is an RFC 3339 UTC time with milliseconds' => Timestamp::parse($this->postedAt) === null,
            "net is in {$currency}" => $net !== null && $net->currency !== $currency,
            'balance is a lowercase code' => preg_match(DocumentChange::CODE, $balance) !== 1,
            'date and availableOn are calendar dates Y-m-d' => ($date !== null && !DocumentDates::date($date)) || ($availableOn !== null && !DocumentDates::date($availableOn)),
            'original has the sign of the amount' => $original !== null && $original->amount_minor * $amount->amount_minor < 0,
            'a rate converts the original amount to the currency of the balance' => $rate !== null && ($original === null
                ? $rate->base !== $currency && $rate->quote !== $currency : !$rate->converts($original->currency, $currency)),
            'payout, transfer and reverses are 1 to 191 characters' => (is_string($payout) && !$id($payout)) || $payout === '' || !$id($transfer) || !$id($reverses),
            'a payout names its own id' => $kind === self::PAYOUT && !is_string($payout),
            'itemized belongs to a payout' => $itemized !== null && $kind !== self::PAYOUT,
            'a movement does not reverse itself' => $reverses === $sourceId,
            'providerType is 1 to 64 characters' => $providerType !== null && !EventValidator::boundedString($providerType, 1, 64),
        ]));

        foreach (is_array($fees) ? $fees : [] as $fee) {
            if (!$fee instanceof PaymentFee || $fee->money->currency !== $currency) {
                $errors[] = "fees are PaymentFee objects in {$currency}; a fee of another balance is a movement of its own";
                break;
            }
        }

        foreach ($references as $name => $value) {
            if (preg_match(DocumentChange::CODE, (string) $name) !== 1 || !is_string($value) || preg_match(self::REFERENCE, $value) !== 1) {
                $errors[] = 'references are ids by a lowercase code';
                break;
            }
        }

        if ($errors !== []) {
            throw new \InvalidArgumentException('Invalid settlement entry: ' . implode('; ', $errors) . '.');
        }
    }

    /** The fees it cost, less those given back; null when they are unknown. */
    public function feeTotal(): ?Money
    {
        if ($this->fees instanceof Unavailable) {
            return null;
        }

        return array_reduce($this->fees, static fn (Money $sum, PaymentFee $fee) => $fee->direction === PaymentFee::RETURNED ? $sum->subtract($fee->money) : $sum->add($fee->money),
            new Money(0, $this->amount->currency));
    }

    /** By how much it moved the balance: as told, or the amount less its fees; null when neither is known. */
    public function movement(): ?Money
    {
        $fees = $this->feeTotal();

        return $this->net ?? ($fees === null ? null : $this->amount->subtract($fees));
    }

    /** What the amount less its fees is short of the net the provider told; null when one of them is unknown. */
    public function netGap(): ?Money
    {
        $fees = $this->feeTotal();

        return $this->net === null || $fees === null ? null : $this->net->subtract($this->amount->subtract($fees));
    }

    /**
     * What is known, unknown members left out. `payout` is '' for a movement no payout carried yet.
     *
     * @return array<string, mixed>
     */
    public function content(): array
    {
        $fees = $this->fees instanceof Unavailable ? null : array_map(static fn (PaymentFee $f) => $f->toArray(), $this->fees);

        if ($fees !== null) {
            // Two reads may list the same fees in another order.
            usort($fees, static fn (array $a, array $b) => strcmp(json_encode($a, JSON_THROW_ON_ERROR), json_encode($b, JSON_THROW_ON_ERROR)));
        }

        return DocumentChange::normalise(['kind' => $this->kind, 'amount' => $this->amount->toArray(), 'posted_at' => $this->postedAt, 'fees' => $fees, 'net' => $this->net?->toArray(),
            'balance' => $this->balance, 'date' => $this->date, 'available_on' => $this->availableOn, 'original' => $this->original?->toArray(), 'rate' => $this->rate?->toArray(),
            'payout' => $this->payout instanceof Unavailable ? null : (string) $this->payout, 'itemized' => $this->itemized, 'transfer' => $this->transfer,
            'reverses' => $this->reverses, 'references' => $this->references === [] ? null : $this->references, 'provider_type' => $this->providerType,
            'conversion_number' => $this->conversionNumber?->toArray()]);
    }

    /** @internal @param array<string, mixed> $data content() output */
    public static function fromContent(string $sourceId, array $data): self
    {
        $money = static fn (string $key): ?Money => isset($data[$key]) ? Money::fromArray($data[$key]) : null;

        return new self($sourceId, $data['kind'], Money::fromArray($data['amount']), $data['posted_at'],
            isset($data['fees']) ? array_map(PaymentFee::fromArray(...), $data['fees']) : new Unavailable(), $money('net'), $data['balance'], $data['date'] ?? null, $data['available_on'] ?? null,
            $money('original'), isset($data['rate']) ? ExchangeRate::fromArray($data['rate']) : null,
            isset($data['payout']) ? ($data['payout'] === '' ? null : $data['payout']) : new Unavailable(), $data['itemized'] ?? null, $data['transfer'] ?? null,
            $data['reverses'] ?? null, $data['references'] ?? [], $data['provider_type'] ?? null,
            isset($data['conversion_number']) ? ConversionNumber::fromArray($data['conversion_number']) : null);
    }
}
