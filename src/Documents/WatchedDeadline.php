<?php

namespace Elcreator\aFina\Documents;

/**
 * A document deadline as aFina watches it: the deadline the package recorded and where it stands.
 *
 * - `open`: recorded, not yet within its warning time;
 * - `warned`: within `documents.deadlines.warn_before` of its end, `DocumentDeadlineApproaching` published;
 * - `overdue`: its last day ended, `DocumentDeadlineMissed` published;
 * - `fulfilled`: the package reported it met (DocumentRegistry::fulfil() or a status in `fulfilledBy`);
 * - `waived`: an operator with afina_manage set it aside, with a reason.
 *
 * Fulfilled and waived are final. UTC times are RFC 3339 with milliseconds.
 */
final readonly class WatchedDeadline
{
    public const OPEN = 'open';
    public const WARNED = 'warned';
    public const OVERDUE = 'overdue';
    public const FULFILLED = 'fulfilled';
    public const WAIVED = 'waived';
    /** The package that set it says that it no longer applies: not met, and no operator's waiver. */
    public const NOT_APPLICABLE = 'not_applicable';
    public const STATES = [self::OPEN, self::WARNED, self::OVERDUE, self::FULFILLED, self::WAIVED, self::NOT_APPLICABLE];

    /** States the watcher still moves. */
    public const WATCHED = [self::OPEN, self::WARNED, self::OVERDUE];

    /**
     * @param string $dueAt the end of the last day in its time zone, UTC
     * @param string|null $fulfilledStatus `dimension:status` when a status fulfilled it
     * @param string|null $waiveReason personal data: only on the manager pages, removed by an erasure
     * @param string|null $waivedBy the manager who waived it (`manager:<id>`); only on the manager pages
     * @param string|null $notApplicableCode the package's reason code, such as `INVOICE_CANCELLED`
     */
    public function __construct(
        public string $documentId,
        public DocumentDeadline $deadline,
        public string $dueAt,
        public string $state,
        public ?string $warnedAt = null,
        public ?string $overdueAt = null,
        public ?string $fulfilledAt = null,
        public ?string $fulfilledStatus = null,
        public ?string $evidence = null,
        public ?string $waivedAt = null,
        public ?string $waiveReason = null,
        public ?string $waivedBy = null,
        public ?string $notApplicableAt = null,
        public ?string $notApplicableCode = null,
    ) {
    }

    /** Whether it was met after its last day ended. */
    public function late(): bool
    {
        return $this->fulfilledAt !== null && $this->fulfilledAt >= $this->dueAt;
    }

    /**
     * For lists and agent tools; the waiver's reason and actor only with $personal.
     *
     * @return array<string, mixed>
     */
    public function toArray(bool $personal = false): array
    {
        return $this->deadline->toArray() + [
            'due_at' => $this->dueAt,
            'state' => $this->state,
            'warned_at' => $this->warnedAt,
            'overdue_at' => $this->overdueAt,
            'fulfilled_at' => $this->fulfilledAt,
            'fulfilled_status' => $this->fulfilledStatus,
            'late' => $this->late(),
            'evidence' => $this->evidence,
            'waived_at' => $this->waivedAt,
            'not_applicable_at' => $this->notApplicableAt,
            'not_applicable_code' => $this->notApplicableCode,
        ] + ($personal ? ['waive_reason' => $this->waiveReason, 'waived_by' => $this->waivedBy] : []);
    }
}
