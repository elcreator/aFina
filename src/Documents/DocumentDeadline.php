<?php

namespace Elcreator\aFina\Documents;

/**
 * A deadline the package computed for a document, such as the date it must be issued or reported by,
 * kept as data so the manager and other packages can warn. aFina computes none. A later deadline of the
 * same kind replaces the earlier one.
 */
final readonly class DocumentDeadline
{
    public const ISSUE_BY = 'issue_by';
    public const REPORT_BY = 'report_by';
    public const DELIVER_BY = 'deliver_by';
    public const ADVANCE_DOCUMENT_BY = 'advance_document_by';

    /**
     * @param string $kind one of the constants or another lowercase code
     * @param string $due the last day, a calendar date Y-m-d in $timeZone
     * @param string|null $basis the rule it follows, such as `SK 222/2004 § 85o`
     */
    public function __construct(public string $kind, public string $due, public string $timeZone, public ?string $basis = null)
    {
        if (preg_match('/^[a-z][a-z0-9_]{1,31}$/D', $kind) !== 1 || !DocumentDates::date($due)) {
            throw new \InvalidArgumentException('A deadline is a lowercase kind such as report_by and a calendar date Y-m-d.');
        }

        new DocumentDates($timeZone);

        if ($basis !== null && ($basis === '' || mb_strlen($basis) > 191)) {
            throw new \InvalidArgumentException('A deadline basis is 1 to 191 characters.');
        }
    }

    /** @return array{kind: string, due: string, time_zone: string, basis: ?string} */
    public function toArray(): array
    {
        return ['kind' => $this->kind, 'due' => $this->due, 'time_zone' => $this->timeZone, 'basis' => $this->basis];
    }

    /** @param array{kind: string, due: string, time_zone: string, basis?: ?string} $data */
    public static function fromArray(array $data): self
    {
        return new self($data['kind'], $data['due'], $data['time_zone'], $data['basis'] ?? null);
    }
}
