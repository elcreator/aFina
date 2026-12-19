<?php

namespace Elcreator\aFina\Guidance;

use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Events\MoneyException;

/**
 * A calculation beside a setting, with made-up amounts and, where tax matters, a made-up rate. Both come from the
 * declaration only, never from a connection or an order, and nothing reads them back: an example is no default.
 */
final readonly class WorkedExample
{
    /** The same amount as a price with tax and as a price without it. */
    public const PRICING = 'pricing';
    /** One order, invoiced when it is placed, paid or shipped. */
    public const INVOICING = 'invoicing';
    /** Part of a sale given back. */
    public const REFUND = 'refund';
    /** A payment less the provider's fee, booked to the bank account or to a clearing account. */
    public const PAYMENT_ACCOUNTS = 'payment_accounts';

    public const TYPES = [self::PRICING, self::INVOICING, self::REFUND, self::PAYMENT_ACCOUNTS];

    /** Whole units, so they fit a currency with any number of decimal places. */
    private const DEFAULTS = ['amount' => '120', 'currency' => 'EUR', 'rate' => '20', 'refund' => '30', 'fee' => '3'];

    private Money $amount;
    private Money $refund;
    private Money $fee;

    /**
     * @param string $type one of TYPES
     * @param string $amount the price or the payment, a decimal string in $currency
     * @param string $rate made-up percentage (pricing, refund)
     * @param string $refund the part given back (refund)
     * @param string $fee what the provider keeps (payment_accounts)
     */
    public function __construct(
        public string $type,
        string $amount = self::DEFAULTS['amount'],
        public string $currency = self::DEFAULTS['currency'],
        public string $rate = self::DEFAULTS['rate'],
        string $refund = self::DEFAULTS['refund'],
        string $fee = self::DEFAULTS['fee'],
    ) {
        if (!in_array($type, self::TYPES, true)) {
            throw new GuidanceException('Unknown kind of example; known are ' . implode(', ', self::TYPES) . '.');
        }

        try {
            $this->amount = Money::fromDecimalString($amount, $currency);
            $this->refund = Money::fromDecimalString($type === self::REFUND ? $refund : '0', $currency);
            $this->fee = Money::fromDecimalString($type === self::PAYMENT_ACCOUNTS ? $fee : '0', $currency);
            TaxSplit::exclusive($this->amount, $rate);
        } catch (MoneyException $e) {
            throw new GuidanceException("An amount of the {$type} example does not fit {$currency}: {$e->getMessage()}");
        }

        if ($this->amount->amount_minor <= 0 || $this->refund->amount_minor < 0 || $this->fee->amount_minor < 0
            || $this->refund->compare($this->amount) > 0 || $this->fee->compare($this->amount) > 0) {
            throw new GuidanceException("The {$type} example needs an amount above zero and a refund or fee within it.");
        }
    }

    /** @param mixed $data a type, or a map with `type` and the constructor's other arguments as strings */
    public static function from(mixed $data): self
    {
        if ($data instanceof self) {
            return $data;
        }

        $data = is_string($data) ? ['type' => $data] : $data;

        if (!is_array($data) || !is_string($data['type'] ?? null) || array_diff_key($data, ['type' => 1] + self::DEFAULTS) !== [] || array_filter($data, 'is_string') !== $data) {
            throw new GuidanceException('An example is a type, or a map of strings with type, amount, currency, rate, refund and fee.');
        }

        return new self(...$data);
    }

    /** @return array<string, string> */
    public function toArray(): array
    {
        return ['type' => $this->type, 'amount' => $this->amount->toDecimalString(), 'currency' => $this->currency] + match ($this->type) {
            self::PRICING => ['rate' => $this->rate],
            self::REFUND => ['rate' => $this->rate, 'refund' => $this->refund->toDecimalString()],
            self::PAYMENT_ACCOUNTS => ['fee' => $this->fee->toDecimalString()],
            default => [],
        };
    }

    /** Whether it shows a tax rate, which its title then calls made up. */
    public function taxed(): bool
    {
        return in_array($this->type, [self::PRICING, self::REFUND], true);
    }

    /**
     * Its sentences: keys of lang/en/guidance.php and the computed amounts they take.
     *
     * @return array<string, array<string, string>>
     */
    public function lines(): array
    {
        $amount = self::text($this->amount);
        $sale = TaxSplit::inclusive($this->amount, $this->rate);
        $part = TaxSplit::inclusive($this->refund, $this->rate);

        return match ($this->type) {
            self::PRICING => [
                'pricing_inclusive' => self::split(TaxSplit::inclusive($this->amount, $this->rate)),
                'pricing_exclusive' => self::split(TaxSplit::exclusive($this->amount, $this->rate)),
                'pricing_rounding' => ['unit' => self::text(new Money(1, $this->currency))],
                'pricing_ask' => [],
            ],
            self::INVOICING => [
                'invoicing_case' => ['amount' => $amount],
                'invoicing_ordered' => ['amount' => $amount],
                'invoicing_paid' => ['amount' => $amount],
                'invoicing_shipped' => ['amount' => $amount],
                'invoicing_ask' => [],
            ],
            self::REFUND => [
                'refund_sale' => self::split($sale),
                'refund_part' => self::split($part),
                'refund_left' => self::split($sale->without($part)),
                'refund_ask' => [],
            ],
            default => array_fill_keys(['accounts_case', 'accounts_bank', 'accounts_clearing'], [
                'amount' => $amount,
                'fee' => self::text($this->fee),
                'payout' => self::text($this->amount->subtract($this->fee)),
                'zero' => self::text(new Money(0, $this->currency)),
            ]) + ['accounts_ask' => []],
        };
    }

    /** @return array{net: string, tax: string, gross: string} */
    private static function split(TaxSplit $split): array
    {
        return ['net' => self::text($split->net), 'tax' => self::text($split->tax), 'gross' => self::text($split->gross)];
    }

    /** The minor units exactly, as no float could for a large amount. */
    private static function text(Money $money): string
    {
        return $money->toDecimalString() . ' ' . $money->currency;
    }
}
