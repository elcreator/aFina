<?php

namespace Elcreator\aFina\Settlement;

use Elcreator\aFina\Fx\ExchangeRate;

/**
 * The number a provider gave with a converted movement, exactly as given. It is evidence and no exchange rate: it names no
 * currencies, so nothing is calculated or checked with it. What is known as a pair is an ExchangeRate.
 */
final readonly class ConversionNumber
{
    /** The provider applies it to amounts in minor units, such as cents. */
    public const MINOR_UNITS = 'minor_units';
    /** The provider applies it to amounts in major units, such as euros. */
    public const MAJOR_UNITS = 'major_units';

    /**
     * @param string $number a decimal string above zero, its digits as the provider wrote them
     * @param string|null $unit one of the constants, null when the provider does not say
     */
    public function __construct(public string $number, public ?string $unit = null)
    {
        if (preg_match(ExchangeRate::RATE, $number) !== 1 || preg_match('/[1-9]/', $number) !== 1) {
            throw new \InvalidArgumentException('A conversion number is a decimal string above zero, such as 0.92.');
        }

        if (!in_array($unit, [null, self::MINOR_UNITS, self::MAJOR_UNITS], true)) {
            throw new \InvalidArgumentException('The unit of a conversion number is minor_units, major_units or null.');
        }
    }

    /** @return array{number: string, unit?: string} */
    public function toArray(): array
    {
        return ['number' => $this->number] + ($this->unit === null ? [] : ['unit' => $this->unit]);
    }

    /** @param array<string, mixed> $data toArray() output */
    public static function fromArray(array $data): self
    {
        return new self($data['number'], $data['unit'] ?? null);
    }
}
