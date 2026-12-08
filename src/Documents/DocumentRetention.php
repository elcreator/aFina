<?php

namespace Elcreator\aFina\Documents;

/**
 * How long a legal document must be kept, from `documents.retention`: a number of years after the end of
 * the calendar year of its legal issue date, per jurisdiction and optionally per kind (`SK.fiscal_receipt`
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
     * @return array{basis: ?string, until: ?string}
     */
    public function for(?string $jurisdiction, string $kind, ?DocumentDates $dates): array
    {
        $rule = ($jurisdiction === null ? null : ($this->rules["{$jurisdiction}.{$kind}"] ?? $this->rules[$jurisdiction] ?? null)) ?? $this->rules['default'] ?? [];
        $years = is_int($rule['years'] ?? null) && $rule['years'] > 0 ? $rule['years'] : null;
        $basis = is_string($rule['basis'] ?? null) && $rule['basis'] !== '' ? mb_substr($rule['basis'], 0, 191) : null;
        $issue = $dates?->issue;

        return ['basis' => $basis, 'until' => $years === null || $issue === null ? null : ((int) substr($issue, 0, 4) + $years) . '-12-31'];
    }

    /** Whether the period of a document has ended by $today (Y-m-d in the issuer's time zone). Never with an open end. */
    public static function mayDelete(LegalDocument $document, string $today): bool
    {
        return $document->retainUntil !== null && $today > $document->retainUntil;
    }
}
