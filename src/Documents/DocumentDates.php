<?php

namespace Elcreator\aFina\Documents;

/**
 * The legal dates of a document as calendar dates (`Y-m-d`) in the issuer's time zone, as the issuing
 * system wrote them: never derived from a UTC timestamp. Kept apart from the UTC times of events.
 */
final readonly class DocumentDates
{
    /**
     * @param string $timeZone IANA zone of the jurisdiction, such as Europe/Bratislava
     * @param string|null $issue the issue date printed on the document
     * @param string|null $supply the date of supply
     * @param string|null $taxPoint the date the tax became chargeable, where it differs
     * @param string|null $payment the date of the payment the document records (an advance, say)
     */
    public function __construct(
        public string $timeZone,
        public ?string $issue = null,
        public ?string $supply = null,
        public ?string $taxPoint = null,
        public ?string $payment = null,
    ) {
        try {
            new \DateTimeZone($timeZone);
        } catch (\Exception) {
            throw new \InvalidArgumentException('Document dates need an IANA time zone such as Europe/Bratislava.');
        }

        foreach (['issue' => $issue, 'supply' => $supply, 'taxPoint' => $taxPoint, 'payment' => $payment] as $name => $date) {
            if ($date !== null && !self::date($date)) {
                throw new \InvalidArgumentException("The {$name} date is a calendar date Y-m-d.");
            }
        }
    }

    public static function date(mixed $value): bool
    {
        return is_string($value) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $value, $m) === 1 && checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
    }

    /** @return array{time_zone: string, issue: ?string, supply: ?string, tax_point: ?string, payment: ?string} */
    public function toArray(): array
    {
        return ['time_zone' => $this->timeZone, 'issue' => $this->issue, 'supply' => $this->supply, 'tax_point' => $this->taxPoint, 'payment' => $this->payment];
    }
}
