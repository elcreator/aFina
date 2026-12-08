<?php

namespace Elcreator\aFina\Documents;

use Carbon\CarbonImmutable;

/**
 * A deadline the package computed for a document, such as the date it must be issued or reported by.
 * aFina computes none and never says one is legally right: it stores the date and the rule the package
 * names, watches it (DeadlineWatcher) and publishes `DocumentDeadlineApproaching` and
 * `DocumentDeadlineMissed`. A later deadline of the same kind replaces the earlier one.
 *
 * The package marks it met with DocumentRegistry::fulfil(), or names the statuses that meet it in
 * `$fulfilledBy`: the first of them that becomes current on the document fulfils it.
 */
final readonly class DocumentDeadline
{
    public const ISSUE_BY = 'issue_by';
    public const REPORT_BY = 'report_by';
    public const DELIVER_BY = 'deliver_by';
    public const ADVANCE_DOCUMENT_BY = 'advance_document_by';

    /** @var array<string, list<string>> */
    public array $fulfilledBy;

    /**
     * @param string $kind one of the constants or another lowercase code
     * @param string $due the last day, a calendar date Y-m-d in $timeZone
     * @param string|null $basis the rule it follows, such as `SK 222/2004 § 85o`
     * @param array<string, list<string>> $fulfilledBy dimension => statuses that meet it, such as
     *        `[DocumentStatus::REPORTING => [DocumentStatus::REPORTED]]`
     */
    public function __construct(public string $kind, public string $due, public string $timeZone, public ?string $basis = null, array $fulfilledBy = [])
    {
        if (preg_match('/^[a-z][a-z0-9_]{1,31}$/D', $kind) !== 1 || !DocumentDates::date($due)) {
            throw new \InvalidArgumentException('A deadline is a lowercase kind such as report_by and a calendar date Y-m-d.');
        }

        new DocumentDates($timeZone);

        if ($basis !== null && ($basis === '' || mb_strlen($basis) > 191)) {
            throw new \InvalidArgumentException('A deadline basis is 1 to 191 characters.');
        }

        $this->fulfilledBy = self::statuses($fulfilledBy);
    }

    /** The first instant after the last day: midnight at its end in its time zone, as UTC. */
    public function dueAt(): CarbonImmutable
    {
        return CarbonImmutable::parse($this->due, $this->timeZone)->startOfDay()->addDay()->utc();
    }

    /** Whether reaching $status in $dimension meets it. */
    public function fulfilledOn(string $dimension, string $status): bool
    {
        return in_array($status, $this->fulfilledBy[$dimension] ?? [], true);
    }

    /** @return array{kind: string, due: string, time_zone: string, basis: ?string, fulfilled_by?: array<string, list<string>>} */
    public function toArray(): array
    {
        return ['kind' => $this->kind, 'due' => $this->due, 'time_zone' => $this->timeZone, 'basis' => $this->basis]
            + ($this->fulfilledBy === [] ? [] : ['fulfilled_by' => $this->fulfilledBy]);
    }

    /** @param array{kind: string, due: string, time_zone: string, basis?: ?string, fulfilled_by?: array<string, list<string>>} $data */
    public static function fromArray(array $data): self
    {
        return new self($data['kind'], $data['due'], $data['time_zone'], $data['basis'] ?? null, $data['fulfilled_by'] ?? []);
    }

    /**
     * In DocumentStatus order, without repeats, so equal declarations compare equal.
     *
     * @return array<string, list<string>>
     */
    private static function statuses(array $given): array
    {
        $out = [];

        foreach (DocumentStatus::DIMENSIONS as $dimension) {
            $statuses = $given[$dimension] ?? [];

            if (!is_array($statuses)) {
                throw new \InvalidArgumentException('fulfilledBy maps a dimension to a list of its statuses.');
            }

            foreach ($statuses as $status) {
                if (!DocumentStatus::valid($dimension, $status)) {
                    throw new \InvalidArgumentException("A {$dimension} status in fulfilledBy is one of " . implode(', ', DocumentStatus::VALUES[$dimension]) . '.');
                }
            }

            $statuses = array_values(array_intersect(DocumentStatus::VALUES[$dimension], $statuses));

            if ($statuses !== []) {
                $out[$dimension] = $statuses;
            }

            unset($given[$dimension]);
        }

        if ($given !== []) {
            throw new \InvalidArgumentException('fulfilledBy names only dimensions: ' . implode(', ', DocumentStatus::DIMENSIONS) . '.');
        }

        return $out;
    }
}
