<?php

namespace Elcreator\aFina\Periods;

use Elcreator\aFina\Delivery\Subject;
use Elcreator\aFina\Documents\DocumentDeadline;

/** A posting as PostingRegistry and PeriodQueries return it. */
final readonly class PostingRecord
{
    /** Nothing stands against it; begin() checks once more. */
    public const READY = 'ready';
    /** A person has to decide, or the period has to open. Nothing may be sent. */
    public const WAITING = 'waiting';
    /** Handed to the accounting system; the outcome may be unknown. The day and the key stay as they are. */
    public const SENDING = 'sending';
    /** The accounting system has it. Final. */
    public const POSTED = 'posted';
    /** The accountant's own entry stands for it: do not send it. Final, unless a person undoes a link an agent made. */
    public const EXTERNAL = 'external';

    /** A person says that the period takes the original day. */
    public const ORIGINAL = 'original';
    /** A person chose another day. */
    public const ADJUSTMENT = 'adjustment';

    /**
     * @param AccountingDates $dates as the sources gave them, whatever was decided later
     * @param AccountingDate|null $postingDate the day to post on: the source's, or the one a person chose
     * @param string $key idempotency key of the remote write; a new one only after a known refusal
     * @param PeriodCheck $period what the posting was last checked against
     * @param string|null $route the decision in effect: ORIGINAL, ADJUSTMENT or EXTERNAL
     * @param string|null $reference of the entry in the accounting system, ours or the accountant's
     * @param string|null $rejection why the accounting system refused it last; it stays after a decision
     * @param list<DocumentDeadline> $deadlines of the plan
     * @param list<Subject> $orders
     * @param string|null $heldUntil RFC 3339 UTC; until then an adjustment decided by an agent is not sent
     * @param int|null $agentDecision id of the agent's decision in effect, see AgentDecisions
     * @param bool $undone a person undid an agent's decision here: only people decide from then on, also after a person has decided
     */
    public function __construct(
        public string $id,
        public Ledger $ledger,
        public string $eventKey,
        public string $purpose,
        public string $status,
        public AccountingDates $dates,
        public ?AccountingDate $postingDate,
        public string $key,
        public PeriodCheck $period,
        public ?string $route,
        public ?string $reviewCode,
        public ?string $actor,
        public ?string $reason,
        public ?string $evidence,
        public ?string $reference,
        public ?string $rejection,
        public ?string $rejectedAt,
        public array $deadlines,
        public bool $adjustable,
        public ?string $documentId,
        public array $orders,
        public ?string $heldUntil = null,
        public ?int $agentDecision = null,
        public bool $undone = false,
    ) {
    }

    public function ready(): bool
    {
        return $this->status === self::READY;
    }

    public function waiting(): bool
    {
        return $this->status === self::WAITING;
    }

    /** Whether to send it now, or to find out what became of it: run the operation under `key`. */
    public function sending(): bool
    {
        return $this->status === self::SENDING;
    }

    /** Whether nothing is left to do. */
    public function done(): bool
    {
        return $this->status === self::POSTED || $this->status === self::EXTERNAL;
    }

    /** Whether it goes to another day than the source's, so the entry must say that it adjusts an earlier one. */
    public function adjusts(): bool
    {
        return $this->route === self::ADJUSTMENT;
    }
}
