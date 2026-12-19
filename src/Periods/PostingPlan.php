<?php

namespace Elcreator\aFina\Periods;

use Elcreator\aFina\Delivery\Subject;
use Elcreator\aFina\Documents\DocumentChange;
use Elcreator\aFina\Documents\DocumentDeadline;
use Elcreator\aFina\Events\EventValidator;

/** What a connector wants to write into a ledger, for PostingRegistry::plan(). A retry passes the same event key. */
final readonly class PostingPlan
{
    /** @var list<string> */
    public array $required;
    /** @var list<DocumentDeadline> */
    public array $deadlines;
    /** @var list<Subject> */
    public array $orders;

    /**
     * @param string $eventKey the connector's stable key of the posting in this ledger, such as `credit_note:refund:17`
     * @param string $purpose what it is, as a lowercase code such as `invoice`, `payment` or `credit_note`
     * @param AccountingDates $dates as the sources gave them; once recorded they do not change
     * @param list<string> $required AccountingDates kinds the posting cannot do without; POSTING always is one
     * @param bool $refusesLocked the accounting system itself refuses a posting into a locked period, so an unknown
     *        period may be tried; otherwise a person is asked
     * @param bool $adjustable the connector can post this as an adjustment on another day, chosen by a person, and the
     *        rules of the ledger permit it
     * @param list<DocumentDeadline> $deadlines shown while the posting waits; those of the document are shown anyway
     * @param string|null $documentId the aFina document it posts
     * @param list<Subject> $orders whose parked deliveries a decision wakes
     */
    public function __construct(
        public Ledger $ledger,
        public string $eventKey,
        public string $purpose,
        public AccountingDates $dates,
        array $required = [],
        public bool $refusesLocked = false,
        public bool $adjustable = false,
        array $deadlines = [],
        public ?string $documentId = null,
        array $orders = [],
    ) {
        $this->required = array_values(array_intersect(AccountingDates::KINDS, [...$required, AccountingDates::POSTING]));

        if (!EventValidator::boundedString($eventKey, 1, 191) || preg_match(DocumentChange::CODE, $purpose) !== 1
            || ($documentId !== null && !EventValidator::boundedString($documentId, 1, 36))) {
            throw new \InvalidArgumentException('A posting has an event key of 1 to 191 characters, a lowercase purpose code and, if any, an aFina document id.');
        }

        if (array_diff($required, AccountingDates::KINDS) !== []) {
            throw new \InvalidArgumentException('Required dates are among ' . implode(', ', AccountingDates::KINDS) . '.');
        }

        $kinds = [];

        foreach ($deadlines as $deadline) {
            $kinds[$deadline instanceof DocumentDeadline ? $deadline->kind : throw new \InvalidArgumentException('Deadlines are DocumentDeadline objects.')] = $deadline;
        }

        $subjects = [];

        foreach ($orders as $order) {
            $subjects[$order instanceof Subject ? $order->key() : throw new \InvalidArgumentException('Orders are Subject objects.')] = $order;
        }

        $this->deadlines = array_values($kinds);
        $this->orders = array_values($subjects);
    }
}
