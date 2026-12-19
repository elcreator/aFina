<?php

namespace Elcreator\aFina\Periods;

use Elcreator\aFina\Documents\DocumentDates;

/**
 * The dates of one accounting event, each by itself. A date nobody gave is null: it is never taken from another one
 * and never today.
 */
final readonly class AccountingDates
{
    /** Printed on the document as its date of issue. */
    public const ISSUE = 'issue';
    /** When the goods or the service were supplied. */
    public const SUPPLY = 'supply';
    /** When the tax became chargeable. */
    public const TAX = 'tax';
    /** When the money moved. */
    public const PAYMENT = 'payment';
    /** The day the entry gets in the ledger; its period decides whether it can be posted. */
    public const POSTING = 'posting';
    /** When the reason for a correction arose, such as the return of the goods. */
    public const CORRECTION = 'correction';
    public const KINDS = [self::ISSUE, self::SUPPLY, self::TAX, self::PAYMENT, self::POSTING, self::CORRECTION];

    public function __construct(
        public ?AccountingDate $issue = null,
        public ?AccountingDate $supply = null,
        public ?AccountingDate $tax = null,
        public ?AccountingDate $payment = null,
        public ?AccountingDate $posting = null,
        public ?AccountingDate $correction = null,
    ) {
    }

    /**
     * The dates of a recorded document. Posting and correction stay null: a document does not print them.
     *
     * @param string $source as in AccountingDate
     */
    public static function ofDocument(DocumentDates $dates, string $source, ?AccountingDate $posting = null, ?AccountingDate $correction = null): self
    {
        $date = static fn (?string $day): ?AccountingDate => $day === null ? null : new AccountingDate($day, $dates->timeZone, $source);

        return new self($date($dates->issue), $date($dates->supply), $date($dates->taxPoint), $date($dates->payment), $posting, $correction);
    }

    public function get(string $kind): ?AccountingDate
    {
        return in_array($kind, self::KINDS, true) ? $this->{$kind} : throw new \InvalidArgumentException('A date is one of ' . implode(', ', self::KINDS) . '.');
    }

    /**
     * @param list<string> $kinds
     * @return list<string> those nobody gave
     */
    public function missing(array $kinds = self::KINDS): array
    {
        return array_values(array_filter($kinds, fn (string $kind) => $this->get($kind) === null));
    }

    /** @return list<string> the dates both know and that are different days */
    public function contradicts(self $other): array
    {
        return array_values(array_filter(self::KINDS, fn (string $kind) => $this->get($kind) !== null && $other->get($kind)?->sameDay($this->get($kind)) === false));
    }

    /** These dates, with those missing here taken from $other. */
    public function with(self $other): self
    {
        return new self(...array_map(fn (string $kind) => $this->get($kind) ?? $other->get($kind), self::KINDS));
    }

    /** @return array<string, array{date: string, time_zone: string, source: string, origin: string, instant: ?string}> known dates only */
    public function toArray(): array
    {
        $out = [];

        foreach (self::KINDS as $kind) {
            if ($this->get($kind) !== null) {
                $out[$kind] = $this->get($kind)->toArray();
            }
        }

        return $out;
    }

    /** @param array<string, array{date: string, time_zone: string, source: string, origin?: string, instant?: ?string}> $data */
    public static function fromArray(array $data): self
    {
        return new self(...array_map(static fn (string $kind) => isset($data[$kind]) ? AccountingDate::fromArray($data[$kind]) : null, self::KINDS));
    }
}
