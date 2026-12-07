<?php

namespace Elcreator\aFina\Events;

/**
 * Canonical money `{amount_minor: int, currency: ISO-4217}`. Integer minor units only;
 * every result stays within the JCS-exact integer range, so it can always be hashed.
 */
final readonly class Money
{
    public function __construct(public int $amount_minor, public string $currency)
    {
        if (CurrencyTable::exponent($currency) === null) {
            throw new MoneyException("Unknown currency code.");
        }

        if (abs($amount_minor) > Jcs::MAX_SAFE_INT) {
            throw new MoneyException('Amount out of range.');
        }
    }

    /** @param array<mixed> $data */
    public static function fromArray(array $data): self
    {
        $keys = array_keys($data);
        sort($keys);

        if ($keys !== ['amount_minor', 'currency'] || !is_int($data['amount_minor']) || !is_string($data['currency'])) {
            throw new MoneyException('Money needs exactly integer amount_minor and string currency.');
        }

        return new self($data['amount_minor'], $data['currency']);
    }

    /** Parses a provider decimal string exactly; extra non-zero fraction digits are an error. */
    public static function fromDecimalString(string $decimal, string $currency): self
    {
        $exp = CurrencyTable::exponent($currency) ?? throw new MoneyException('Unknown currency code.');

        if (!preg_match('/^(-?)(\d+)(?:\.(\d+))?$/', $decimal, $m)) {
            throw new MoneyException('Not a decimal string.');
        }

        $fraction = $m[3] ?? '';
        $kept = substr($fraction, 0, $exp);

        if (rtrim(substr($fraction, $exp), '0') !== '') {
            throw new MoneyException('Too many fraction digits for the currency.');
        }

        $digits = ltrim($m[2] . str_pad($kept, $exp, '0'), '0');

        if ($digits === '') {
            return new self(0, $currency);
        }

        if (strlen($digits) > 16 || (int) $digits > Jcs::MAX_SAFE_INT) {
            throw new MoneyException('Amount out of range.');
        }

        return new self(($m[1] === '-' ? -1 : 1) * (int) $digits, $currency);
    }

    public function toDecimalString(): string
    {
        $exp = CurrencyTable::exponent($this->currency);
        $abs = str_pad((string) abs($this->amount_minor), $exp + 1, '0', STR_PAD_LEFT);
        $text = $exp === 0 ? $abs : substr($abs, 0, -$exp) . '.' . substr($abs, -$exp);

        return ($this->amount_minor < 0 ? '-' : '') . $text;
    }

    /** @return array{amount_minor: int, currency: string} */
    public function toArray(): array
    {
        return ['amount_minor' => $this->amount_minor, 'currency' => $this->currency];
    }

    public function add(self $other): self
    {
        return $this->with($this->amount_minor + $this->sameCurrency($other)->amount_minor);
    }

    public function subtract(self $other): self
    {
        return $this->with($this->amount_minor - $this->sameCurrency($other)->amount_minor);
    }

    public function multiply(int $factor): self
    {
        return $this->with($this->amount_minor * $factor);
    }

    public function negate(): self
    {
        return $this->with(-$this->amount_minor);
    }

    public function compare(self $other): int
    {
        return $this->amount_minor <=> $this->sameCurrency($other)->amount_minor;
    }

    private function sameCurrency(self $other): self
    {
        if ($other->currency !== $this->currency) {
            throw new MoneyException('Currency mismatch.');
        }

        return $other;
    }

    /** An int*int overflow yields a float, which is caught here as out of range. */
    private function with(int|float $amount): self
    {
        if (!is_int($amount)) {
            throw new MoneyException('Amount overflow.');
        }

        return new self($amount, $this->currency);
    }
}
