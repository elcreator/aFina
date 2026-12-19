<?php

namespace Elcreator\aFina\Fx;

use Brick\Math\BigInteger;
use Elcreator\aFina\Documents\DocumentDates;
use Elcreator\aFina\Documents\DocumentTotals;
use Elcreator\aFina\Events\CurrencyTable;
use Elcreator\aFina\Events\EventValidator;
use Elcreator\aFina\Events\Jcs;
use Elcreator\aFina\Events\Money;

/**
 * An exchange rate exactly as its source quoted it: `per` units of `base` cost `rate` units of `quote`, in major
 * units. "EUR 1 = USD 1.1111" is base EUR, quote USD; "JPY 100 = CZK 15.23" is base JPY, quote CZK, per 100.
 * The same quotation converts both ways, so nobody stores a rounded inverse. No floats anywhere.
 */
final readonly class ExchangeRate
{
    public const RATE = '/^\d{1,12}(\.\d{1,18})?$/D';
    public const MAX_PER = 1000000;

    /**
     * @param string $rate a decimal string, more than zero
     * @param string $source where it comes from, such as ECB, CNB, stripe, zoho_invoice or fixed
     * @param string $date the calendar date (Y-m-d) the rate applies to
     * @param string|null $method how it was chosen, such as day_before_supply
     */
    public function __construct(
        public string $base,
        public string $quote,
        public string $rate,
        public string $source,
        public string $date,
        public ?string $method = null,
        public int $per = 1,
    ) {
        $errors = array_keys(array_filter([
            'base and quote are two different ISO 4217 codes' => CurrencyTable::exponent($base) === null || CurrencyTable::exponent($quote) === null || $base === $quote,
            'rate is a decimal string above zero, such as 0.92' => preg_match(self::RATE, $rate) !== 1 || preg_match('/[1-9]/', $rate) !== 1,
            'source is 1 to 64 characters' => !EventValidator::boundedString($source, 1, 64),
            'date is a calendar date Y-m-d' => !DocumentDates::date($date),
            'method is 1 to 64 characters' => $method !== null && !EventValidator::boundedString($method, 1, 64),
            'per is 1 to ' . self::MAX_PER => $per < 1 || $per > self::MAX_PER,
        ]));

        if ($errors !== []) {
            throw new \InvalidArgumentException('Invalid exchange rate: ' . implode('; ', $errors) . '.');
        }
    }

    /** @param array<string, mixed> $data toArray() output */
    public static function fromArray(array $data): self
    {
        return new self((string) $data['base'], (string) $data['quote'], (string) $data['rate'], (string) $data['source'], (string) $data['date'],
            isset($data['method']) ? (string) $data['method'] : null, (int) ($data['per'] ?? 1));
    }

    /**
     * The rate of recorded document totals: units of the tax currency per unit of the document currency. The totals
     * name the tax currency only with `vatInTaxCurrency`; without it the caller must.
     *
     * @return self|null null when the document has no rate
     * @throws FxException the tax currency is unknown
     */
    public static function ofDocument(DocumentTotals $totals, ?string $taxCurrency = null): ?self
    {
        if ($totals->exchangeRate === null) {
            return null;
        }

        $stated = $totals->vatInTaxCurrency?->currency;

        if ($stated !== null && $taxCurrency !== null && $stated !== $taxCurrency) {
            throw new FxException(FxException::CURRENCY, "The document states its VAT in {$stated}, not in {$taxCurrency}.");
        }

        $quote = $stated ?? $taxCurrency ?? throw new FxException(FxException::CURRENCY, 'The document does not say which currency its exchange rate leads to; name the tax currency.');
        $rate = $totals->exchangeRate;

        return new self($totals->total->currency, $quote, $rate['rate'], $rate['source'], $rate['date'], $rate['method'] ?? null);
    }

    /**
     * The same rate in the shape of `DocumentTotals::$exchangeRate` for a document in $documentCurrency.
     *
     * @return array{rate: string, source: string, date: string, method?: string}
     * @throws FxException the currency is not in the pair, or the rate has no exact form with 12 digits and 10 decimals in that direction
     */
    public function forDocument(string $documentCurrency): array
    {
        [$num, $den] = $this->fraction($documentCurrency);

        if ($documentCurrency === $this->base && $this->per === 1 && strlen((string) strrchr($this->rate, '.')) <= 11) {
            $rate = $this->rate; // verbatim: a stored document keeps its content hash
        } else {
            [$scaled, $rest] = $num->multipliedBy('10000000000')->quotientAndRemainder($den);

            // DocumentTotals takes 12 digits before the point and 10 after it.
            if (!$rest->isZero() || $scaled->isZero() || strlen((string) $scaled) > 22) {
                throw new FxException(FxException::INEXACT, "The rate {$this->text()} has no exact form per unit of {$documentCurrency}; ask the source for that quotation.");
            }

            $digits = str_pad((string) $scaled, 11, '0', STR_PAD_LEFT);
            $rate = rtrim(rtrim(substr($digits, 0, -10) . '.' . substr($digits, -10), '0'), '.');
        }

        return ['rate' => $rate, 'source' => $this->source, 'date' => $this->date] + ($this->method === null ? [] : ['method' => $this->method]);
    }

    public function converts(string $from, string $to): bool
    {
        return ($from === $this->base && $to === $this->quote) || ($from === $this->quote && $to === $this->base);
    }

    /**
     * The amount in the other currency of the pair, rounded once, half away from zero, to its minor unit.
     *
     * @throws FxException a currency outside the pair, or a result out of range
     */
    public function convert(Money $money): Money
    {
        return $this->apply($money, false);
    }

    /** What convert() would give if the rate had been read the wrong way round; only to recognise that mistake. */
    public function convertInverted(Money $money): ?Money
    {
        try {
            return $this->apply($money, true);
        } catch (FxException) {
            return null; // out of range: certainly not what was meant
        }
    }

    /** Whether both convert exactly alike, also when one is the other's exact inverse quotation. Source and date may differ. */
    public function sameRate(self $other): bool
    {
        if (!$other->converts($this->base, $this->quote)) {
            return false;
        }

        [$a, $b] = $this->fraction($this->base);
        [$c, $d] = $other->fraction($this->base);

        return $a->multipliedBy($d)->isEqualTo($b->multipliedBy($c));
    }

    /** `1 EUR = 1.1111 USD` */
    public function text(): string
    {
        return "{$this->per} {$this->base} = {$this->rate} {$this->quote}";
    }

    /** @return array{base: string, quote: string, rate: string, per: int, source: string, date: string, method: ?string} */
    public function toArray(): array
    {
        return ['base' => $this->base, 'quote' => $this->quote, 'rate' => $this->rate, 'per' => $this->per, 'source' => $this->source,
            'date' => $this->date, 'method' => $this->method];
    }

    /**
     * $amount * $num / $den as an integer, half away from zero.
     *
     * @internal shared with the difference calculation
     */
    public static function round(BigInteger $amount, BigInteger $num, BigInteger $den): int
    {
        $twice = $amount->abs()->multipliedBy($num)->multipliedBy(2)->plus($den);
        $result = $twice->quotient($den->multipliedBy(2));

        if ($result->isGreaterThan(Jcs::MAX_SAFE_INT)) {
            throw new FxException(FxException::CURRENCY, 'The converted amount is out of range.');
        }

        return $result->toInt() * ($amount->isNegative() ? -1 : 1);
    }

    private function apply(Money $money, bool $inverted): Money
    {
        [$num, $den] = $this->fraction($money->currency);
        $to = $money->currency === $this->base ? $this->quote : $this->base;

        if ($inverted) {
            [$num, $den] = [$den, $num];
        }

        // The rate is in major units; minor units differ between currencies (JPY 0, EUR 2, KWD 3).
        $shift = CurrencyTable::exponent($to) - CurrencyTable::exponent($money->currency);
        $num = $shift > 0 ? $num->multipliedBy(10 ** $shift) : $num;
        $den = $shift < 0 ? $den->multipliedBy(10 ** -$shift) : $den;

        return new Money(self::round(BigInteger::of($money->amount_minor), $num, $den), $to);
    }

    /** @return array{0: BigInteger, 1: BigInteger} units of the other currency per unit of $from, as numerator and denominator */
    private function fraction(string $from): array
    {
        if ($from !== $this->base && $from !== $this->quote) {
            throw new FxException(FxException::CURRENCY, "The rate {$this->text()} does not convert {$from}.");
        }

        [$whole, $fraction] = explode('.', $this->rate) + [1 => ''];
        $rate = BigInteger::of(ltrim($whole . $fraction, '0'));
        $per = BigInteger::of($this->per)->multipliedBy(BigInteger::of('1' . str_repeat('0', strlen($fraction))));

        return $from === $this->base ? [$rate, $per] : [$per, $rate];
    }
}
