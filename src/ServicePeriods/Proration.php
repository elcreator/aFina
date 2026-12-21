<?php

namespace Elcreator\aFina\ServicePeriods;

use Elcreator\aFina\Events\EventValidator;
use Elcreator\aFina\Events\Money;

/**
 * How the source worked out the amount of a ServicePeriod, as evidence: aFina repeats no calculation and corrects
 * none. No Proration at all means that nobody told whether the amount is a part of a full price.
 */
final readonly class Proration
{
    /** Known to be the full price of the whole interval. */
    public const NONE = 'none';
    public const SECOND = 'second';
    public const DAY = 'day';
    public const MONTH = 'month';
    /** Prorated in another way, or in a way the source did not tell. */
    public const OTHER = 'other';
    public const METHODS = [self::NONE, self::SECOND, self::DAY, self::MONTH, self::OTHER];

    /**
     * @param string $method what was counted, a METHODS value
     * @param int|null $part how many of them the amount is for
     * @param int|null $whole how many the full price is for
     * @param Money|null $full the full price, not negative, with or without tax as the amount of the period
     * @param string|null $reference where the proof is kept: the id of a provider's invoice line or of a calculation (1 to 191
     *        characters, no personal data)
     */
    public function __construct(
        public string $method,
        public ?int $part = null,
        public ?int $whole = null,
        public ?Money $full = null,
        public ?string $reference = null,
    ) {
        $errors = array_keys(array_filter([
            'method is one of ' . implode(', ', self::METHODS) => !in_array($method, self::METHODS, true),
            'part and whole are counts, the part not more than the whole' => ($part !== null && $part < 0) || ($whole !== null && $whole < 1)
                || ($part !== null && $whole !== null && $part > $whole),
            'an amount that is not prorated has no part and whole' => $method === self::NONE && ($part !== null || $whole !== null),
            'full is not negative' => $full !== null && $full->amount_minor < 0,
            'reference is 1 to 191 characters' => $reference !== null && !EventValidator::boundedString($reference, 1, 191),
        ]));

        if ($errors !== []) {
            throw new \InvalidArgumentException('Invalid proration: ' . implode('; ', $errors) . '.');
        }
    }

    /** @return array{method: string, part: ?int, whole: ?int, full: array{amount_minor: int, currency: string}|null, reference: ?string} */
    public function toArray(): array
    {
        return ['method' => $this->method, 'part' => $this->part, 'whole' => $this->whole, 'full' => $this->full?->toArray(), 'reference' => $this->reference];
    }

    /** @param array<string, mixed> $data toArray() output */
    public static function fromArray(array $data): self
    {
        foreach (['method' => 'is_string', 'part' => 'is_int', 'whole' => 'is_int', 'full' => 'is_array', 'reference' => 'is_string'] as $key => $is) {
            if (isset($data[$key]) && !$is($data[$key])) {
                throw new \InvalidArgumentException("The {$key} of a proration has the wrong type.");
            }
        }

        return new self($data['method'] ?? '', $data['part'] ?? null, $data['whole'] ?? null, isset($data['full']) ? Money::fromArray($data['full']) : null,
            $data['reference'] ?? null);
    }
}
