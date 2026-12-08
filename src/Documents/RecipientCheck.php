<?php

namespace Elcreator\aFina\Documents;

use Elcreator\aFina\Events\Timestamp;

/**
 * Evidence a package gathered about the recipient at a point in time, kept as data: aFina queries no
 * directory and no VIES itself. Two kinds:
 *
 * - discovery(): is the recipient registered to receive e-invoices (`found`, `not_registered`,
 *   `unknown`)? A recipient not registered is a state the merchant acts on; it never turns into a PDF
 *   fallback or a second invoice on its own.
 * - vatValidation(): the VAT id's validation (`valid`, `invalid`, `unavailable` when the service did not
 *   answer). Evidence of that moment, not proof that every condition of a reverse charge is met.
 *
 * A newer check replaces an older one of the same kind on the document.
 */
final readonly class RecipientCheck
{
    public const DISCOVERY = 'discovery';
    public const VAT_VALIDATION = 'vat_validation';

    public const OUTCOMES = [
        self::DISCOVERY => ['found', 'not_registered', 'unknown'],
        self::VAT_VALIDATION => ['valid', 'invalid', 'unavailable'],
    ];

    /**
     * @param string $source the directory or service asked, such as the access point id or `vies`
     * @param string|null $subject what was looked up: the participant id (`0245:2020123456`) or the VAT id
     * @param string|null $country ISO 3166-1 alpha-2 of the VAT id (vatValidation)
     * @param string|null $reference the service's answer reference, such as a VIES consultation number
     */
    private function __construct(
        public string $kind,
        public string $outcome,
        public string $source,
        public string $at,
        public ?string $subject = null,
        public ?string $country = null,
        public ?string $reference = null,
    ) {
        if (!in_array($outcome, self::OUTCOMES[$kind] ?? [], true)) {
            throw new \InvalidArgumentException("A {$kind} outcome is one of " . implode(', ', self::OUTCOMES[$kind] ?? []) . '.');
        }

        if (Timestamp::parse($at) === null) {
            throw new \InvalidArgumentException('A check time is an RFC 3339 UTC time with milliseconds or a DateTimeInterface.');
        }

        if ($country !== null && preg_match('/^[A-Z]{2}$/D', $country) !== 1) {
            throw new \InvalidArgumentException('A check country is an ISO 3166-1 alpha-2 code in upper case.');
        }

        foreach (['source' => [$source, 64], 'subject' => [$subject, 191], 'reference' => [$reference, 191]] as $name => [$value, $max]) {
            if ($value !== null && ($value === '' || mb_strlen($value) > $max)) {
                throw new \InvalidArgumentException("A check {$name} is 1 to {$max} characters.");
            }
        }
    }

    public static function discovery(string $outcome, string $source, \DateTimeInterface|string $at, ?string $participant = null): self
    {
        return new self(self::DISCOVERY, $outcome, $source, self::time($at), $participant);
    }

    /** @param string $scheme the service, such as `vies` */
    public static function vatValidation(string $outcome, string $scheme, \DateTimeInterface|string $at, ?string $vatId = null, ?string $country = null,
        ?string $reference = null): self
    {
        return new self(self::VAT_VALIDATION, $outcome, $scheme, self::time($at), $vatId, $country, $reference);
    }

    /** @return array<string, ?string> */
    public function toArray(): array
    {
        return ['outcome' => $this->outcome, 'source' => $this->source, 'at' => $this->at, 'subject' => $this->subject,
            'country' => $this->country, 'reference' => $this->reference];
    }

    /** @param array<string, ?string> $data */
    public static function fromArray(string $kind, array $data): self
    {
        return new self($kind, (string) $data['outcome'], (string) $data['source'], (string) $data['at'], $data['subject'] ?? null,
            $data['country'] ?? null, $data['reference'] ?? null);
    }

    private static function time(\DateTimeInterface|string $at): string
    {
        return $at instanceof \DateTimeInterface ? Timestamp::format($at) : $at;
    }
}
