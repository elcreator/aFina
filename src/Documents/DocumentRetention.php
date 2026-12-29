<?php

namespace Elcreator\aFina\Documents;

use Elcreator\aFina\ServicePeriods\ServicePeriod;

/**
 * How long a legal document must be kept, from `documents.retention`: a number of years after the end of
 * the calendar year it relates to (relatesTo()), per jurisdiction and optionally per kind (`SK.fiscal_receipt`
 * before `SK` before `default`). Counting from the end of the year is the later of the year and a shorter
 * tax period, so it never ends early. Without a legal issue date or without years the end stays open.
 * aFina deletes no document; whatever deletes one later must ask mayDelete().
 */
final class DocumentRetention
{
    /** @param array<string, array{years?: int|null, basis?: string|null}> $rules */
    public function __construct(private array $rules = [])
    {
    }

    /** @param array<string, mixed> $settings the `documents` settings */
    public static function fromSettings(array $settings): self
    {
        return new self(is_array($settings['retention'] ?? null) ? $settings['retention'] : []);
    }

    /**
     * The legal basis and the last day to keep a document (Y-m-d), or null for an open end.
     *
     * @param list<ServicePeriod>|null $servicePeriods the service periods the document states
     * @return array{basis: ?string, until: ?string}
     */
    public function for(?string $jurisdiction, string $kind, ?DocumentDates $dates, ?array $servicePeriods = null): array
    {
        $rule = ($jurisdiction === null ? null : ($this->rules["{$jurisdiction}.{$kind}"] ?? $this->rules[$jurisdiction] ?? null)) ?? $this->rules['default'] ?? [];
        $years = is_int($rule['years'] ?? null) && $rule['years'] > 0 ? $rule['years'] : null;
        $basis = is_string($rule['basis'] ?? null) && $rule['basis'] !== '' ? mb_substr($rule['basis'], 0, 191) : null;
        $year = $dates === null ? null : self::yearOf($kind, $dates, $servicePeriods);

        return ['basis' => $basis, 'until' => $years === null || $year === null ? null : ($year + $years) . '-12-31'];
    }

    /**
     * The year the retention of a document counts from. Null without an issue date.
     *
     * @internal for DocumentRegistry and the migration that extends old documents
     * @param list<ServicePeriod>|null $servicePeriods
     */
    public static function yearOf(string $kind, DocumentDates $dates, ?array $servicePeriods): ?int
    {
        $day = self::relatesTo($kind, $dates, $servicePeriods);

        return $day === null ? null : (int) substr($day, 0, 4);
    }

    /**
     * The last day of what a document relates to: the later of its supply and its tax point, else the payment it
     * records, else its issue date. A service period that ends later moves it later. A credit note also counts in the
     * year it was issued. Null without an issue date.
     *
     * @param list<ServicePeriod>|null $servicePeriods
     */
    private static function relatesTo(string $kind, DocumentDates $dates, ?array $servicePeriods): ?string
    {
        if ($dates->issue === null) {
            return null;
        }

        $days = array_filter([$dates->supply, $dates->taxPoint]) ?: [$dates->payment ?? $dates->issue];

        if ($kind === LegalDocument::CREDIT_NOTE) {
            $days[] = $dates->issue;
        }

        foreach ($servicePeriods ?? [] as $period) {
            $days[] = self::lastDay($period, $dates->timeZone);
        }

        return max(array_filter($days));
    }

    /** The last day of a period; an end nobody said is excluded counts as included, an open or unknown one as the start. */
    private static function lastDay(ServicePeriod $period, string $timeZone): ?string
    {
        if ($period->end !== null && $period->end !== ServicePeriod::OPEN && $period->endIncluded === null) {
            $period = new ServicePeriod($period->source, $period->id, end: $period->end, endIncluded: true, timeZone: $period->timeZone);
        }

        $zone = $period->timeZone ?? $timeZone;

        return $period->lastDay($zone) ?? $period->firstDay($zone);
    }

    /** Whether the period of a document has ended by $today (Y-m-d in the issuer's time zone). Never with an open end. */
    public static function mayDelete(LegalDocument $document, string $today): bool
    {
        return $document->retainUntil !== null && $today > $document->retainUntil;
    }
}
