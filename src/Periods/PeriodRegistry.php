<?php

namespace Elcreator\aFina\Periods;

use Carbon\Carbon;
use Elcreator\aFina\Advice\DecisionEvidence;
use Elcreator\aFina\Delivery\Parking;
use Elcreator\aFina\Delivery\Subject;
use Elcreator\aFina\Documents\DocumentDates;
use Elcreator\aFina\Documents\DocumentDeadline;
use Elcreator\aFina\Events\EventValidator;
use Elcreator\aFina\Events\Jcs;
use Elcreator\aFina\Events\Timestamp;
use Elcreator\aFina\Review\ReviewException;
use Elcreator\aFina\Security\SecretMask;
use Illuminate\Database\Connection as DbConnection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Elcreator\aFina\Support\RowTimes;

/**
 * Where connectors report the periods of their ledgers and check each posting against them. Optional: a connector
 * that does not call it works as before. Each call is one transaction on the kernel connection, joining the caller's
 * when one is open; in a transaction that also publishes, publish first (see Parking::wakeKey()).
 *
 * The way of a posting: plan() records it, begin() checks it once more and hands out the idempotency key, then
 * posted(), rejected() or notPosted() tells the outcome. Between begin() and the outcome the day and the key are
 * frozen, since the accounting system may have the entry already. Only a known refusal gives a new key, so one
 * posting makes one entry however often it is retried.
 *
 * The source's dates are never changed. A posting that meets a locked period waits for a person or for a newer
 * report that says open. aFina never opens a period, and never moves a posting to another day by itself.
 *
 * An adjustment or a linked entry that an agent decided stays listed (AgentDecisions) until a person confirms or undoes it,
 * and such an adjustment is held for a while before begin() hands it out. An agent never posts on the original day, and
 * decides nothing more about a posting once a person undid an agent's decision there, whatever people decided since.
 *
 * Locks go from the ledger to the posting to its review or the agent's decision; the ledger's keeps the last two apart.
 */
final class PeriodRegistry
{
    /** A date the posting needs is not known. */
    public const DATE_MISSING = 'POSTING_DATE_MISSING';
    /** The accounting system reported the period as locked. */
    public const LOCKED = 'PERIOD_LOCKED';
    /** It refused the posting, whatever the check had said. */
    public const REFUSED = 'PERIOD_REFUSED';
    /** Nobody knows whether the period is open, the accounting system would not refuse, and no standing answer covers it. */
    public const UNKNOWN = 'PERIOD_UNKNOWN';
    /** A person undid an agent's decision and nothing else stands against the posting. It never goes on by itself then. */
    public const UNDONE = 'DECISION_UNDONE';
    /** Not a review: an agent's adjustment that is not sent yet, so that a person can still undo it. */
    public const HELD = 'DECISION_HELD';

    /** How long an agent's adjustment is held unless `periods.agent_adjustment_hold_hours` says otherwise. The only place of this default. */
    public const AGENT_HOLD_HOURS = 24;

    private const OUTCOMES = [AgentDecisions::CONFIRM => 'confirmed', AgentDecisions::UNDO => PeriodQueries::UNDONE];

    private const NO_DECISION = ['route' => null, 'route_date' => null, 'actor' => null, 'reason' => null, 'evidence' => null, 'held_until' => null, 'decision_id' => null];

    private PeriodQueries $queries;

    public function __construct(?PeriodQueries $queries = null, private ?string $connection = null)
    {
        $this->queries = $queries ?? new PeriodQueries(connection: $connection);
    }

    /**
     * Records what the accounting system says about all periods of a ledger. It replaces the report before: a day it
     * does not cover is unknown. Postings that waited for the period become ready and their orders' deliveries wake.
     *
     * @param list<Period> $periods see Period::lockedThrough() for a system with one lock date
     * @param string $timeZone of the books
     * @param string $source where the answer is from, such as `zoho_transaction_lock`
     * @param \DateTimeInterface|string|null $checkedAt when the system was asked; now by default and at the latest.
     *        An answer older than the recorded one is ignored.
     */
    public function report(Ledger $ledger, array $periods, string $timeZone, string $source, \DateTimeInterface|string|null $checkedAt = null): void
    {
        new DocumentDates($timeZone); // checks the zone
        $now = Timestamp::format(Carbon::now());
        $at = ($checkedAt instanceof \DateTimeInterface ? Timestamp::format($checkedAt) : $checkedAt) ?? $now;

        if (Timestamp::parse($at) === null || !EventValidator::boundedString($source, 1, 191)) {
            throw new \InvalidArgumentException('A period report has a source of 1 to 191 characters and an RFC 3339 UTC time with milliseconds.');
        }

        foreach ($periods as $period) {
            if (!$period instanceof Period) {
                throw new \InvalidArgumentException('A period report has Period objects.');
            }
        }

        $at = min($at, $now);
        $json = self::json(array_map(static fn (Period $p) => $p->toArray(), array_values($periods)));

        $this->db()->transaction(function (DbConnection $db) use ($ledger, $timeZone, $source, $at, $json) {
            $head = $this->ledger($db, $ledger);
            $known = $head->report_id === null ? null : $db->table(PeriodQueries::REPORTS)->where('id', $head->report_id)->lockForUpdate()->first();

            if ($known !== null && $at < $known->checked_at) {
                return;
            }

            if ($known !== null && $known->periods === $json && $known->time_zone === $timeZone && $known->source === $source) {
                $db->table(PeriodQueries::REPORTS)->where('id', $known->id)->update(['checked_at' => $at]);
            } else {
                $head->report_id = $db->table(PeriodQueries::REPORTS)->insertGetId(['ledger_id' => $head->id, 'periods' => $json, 'time_zone' => $timeZone,
                    'source' => $source, 'first_at' => $at, 'checked_at' => $at, 'created_at' => Carbon::now()]);
                $db->table(PeriodQueries::LEDGERS)->where('id', $head->id)->update(['report_id' => $head->report_id, 'updated_at' => Carbon::now()]);
            }

            $waiting = $db->table(PeriodQueries::POSTINGS)->where('ledger_id', $head->id)->where('status', PostingRecord::WAITING)->orderBy('id')->lockForUpdate()->get()->all();
            $checked = array_map(fn (object $row) => $this->evaluate($db, $head, $row), $waiting);
            $this->wake($db, array_filter($checked, static fn (object $row) => $row->status === PostingRecord::READY));
        });
    }

    /**
     * Records a posting, or what is new about one recorded under the same ledger and event key, and checks it. Dates
     * that were missing are added. Call it at every attempt, after report(); go on only with begin().
     *
     * @throws PeriodException DATES_CHANGED when a recorded date would change: a corrected source is a posting of its own;
     *         UNKNOWN or STATE for a wrong document
     */
    public function plan(PostingPlan $plan): PostingRecord
    {
        return $this->db()->transaction(function (DbConnection $db) use ($plan) {
            $ledger = $this->ledger($db, $plan->ledger);
            $identity = ['ledger_id' => $ledger->id, 'event_key' => $plan->eventKey];
            // The ledger row is locked, so nobody else inserts the same posting meanwhile.
            $row = $db->table(PeriodQueries::POSTINGS)->where($identity)->lockForUpdate()->first();
            $this->assertDocument($db, $plan, $row);
            $options = ['required' => self::json($plan->required), 'refuses_locked' => $plan->refusesLocked, 'adjustable' => $plan->adjustable];

            if ($row === null) {
                $row = $this->row($db, (int) $db->table(PeriodQueries::POSTINGS)->insertGetId($identity + $options + [
                    'uuid' => (string) Str::uuid(),
                    'purpose' => $plan->purpose,
                    'status' => PostingRecord::WAITING,
                    'dates' => self::json($plan->dates->toArray()),
                    'deadlines' => self::json(self::arrays($plan->deadlines)),
                    'orders' => self::json(self::arrays($plan->orders)),
                    'document_id' => $plan->documentId,
                    'created_at' => Carbon::now(),
                ]));
                $this->log($db, $row, 'planned', ['dates' => $plan->dates->toArray()]);

                return $this->record($db, $ledger, $this->evaluate($db, $ledger, $row));
            }

            $dates = AccountingDates::fromArray(PeriodQueries::decode($row->dates));
            $changed = $dates->contradicts($plan->dates);

            if ($changed !== []) {
                throw new PeriodException(PeriodException::DATES_CHANGED, "Posting {$plan->eventKey} is recorded with another date (" . implode(', ', $changed)
                    . '). Its dates do not change: plan what corrects it under an event key of its own.', $changed);
            }

            $added = array_flip(array_diff($dates->missing(), $plan->dates->missing()));
            // A later deadline of the same kind replaces the earlier one, as on a document.
            $deadlines = array_column([...PeriodQueries::decode($row->deadlines), ...self::arrays($plan->deadlines)], null, 'kind');
            $orders = Subject::list([...PeriodQueries::decode($row->orders), ...self::arrays($plan->orders)]);
            $update = [
                'deadlines' => self::json(array_values($deadlines)),
                'orders' => self::json(self::arrays($orders)),
                'document_id' => $plan->documentId ?? $row->document_id,
            ];

            if ($added !== []) {
                $update['dates'] = self::json($dates->with($plan->dates)->toArray());
                $this->log($db, $row, 'dates_added', ['dates' => array_intersect_key($plan->dates->toArray(), $added)]);
            }

            // What is on its way or settled was decided by the options it had then.
            $row = $this->update($db, $row, $update + (in_array($row->status, [PostingRecord::READY, PostingRecord::WAITING], true) ? $options : []));

            return $this->record($db, $ledger, $this->evaluate($db, $ledger, $row));
        });
    }

    /**
     * Right before the remote write: checks the period once more and, if nothing stands against it, freezes the day
     * and the key. Go on when the answer is sending(), with its `key` and `postingDate`. A repeated call gives the
     * same key, so a lost answer is looked up and not written again.
     *
     * @throws PeriodException UNKNOWN
     */
    public function begin(string $id): PostingRecord
    {
        return $this->on($id, function (DbConnection $db, object $ledger, object $row): object {
            $row = $this->evaluate($db, $ledger, $row);

            if ($row->status !== PostingRecord::READY) {
                return $row;
            }

            $this->log($db, $row, 'sending', ['date' => PeriodQueries::postingDate($row)?->toArray(), 'route' => $row->route, 'period' => PeriodQueries::decode($row->period)]
                + (isset($row->decision_id) ? ['decision' => (int) $row->decision_id] : []));

            return $this->update($db, $row, ['status' => PostingRecord::SENDING]);
        });
    }

    /**
     * The accounting system has the entry. The same report again changes nothing. One that comes after a refusal of
     * the same attempt wins over it: the entry exists.
     *
     * @param string $key PostingRecord::$key of the attempt
     * @param string $reference the entry's id or number in the accounting system
     * @throws PeriodException DUPLICATE when another entry stands for it already; STATE for an attempt that was not
     *         begun or is not the one on its way
     */
    public function posted(string $id, string $key, string $reference): PostingRecord
    {
        if (!EventValidator::boundedString($reference, 1, 191)) {
            throw new \InvalidArgumentException('The reference of the entry is 1 to 191 characters.');
        }

        return $this->on($id, function (DbConnection $db, object $ledger, object $row) use ($key, $reference): object {
            if ($row->status === PostingRecord::POSTED && $row->reference === $reference) {
                return $row;
            }

            if (in_array($row->status, [PostingRecord::POSTED, PostingRecord::EXTERNAL], true)) {
                throw new PeriodException(PeriodException::DUPLICATE, "Posting {$row->event_key} already has the entry {$row->reference}; {$reference} is a second one.");
            }

            $attempt = $this->attempt($row, $key);
            $sent = $db->table(PeriodQueries::LOG)->where('posting_id', $row->id)->where('event', 'sending')->where('attempt', $attempt)->lockForUpdate()->first();

            if ($sent === null || ($row->status === PostingRecord::SENDING && $attempt !== (int) $row->attempt)) {
                throw new PeriodException(PeriodException::STATE, $sent === null ? 'The attempt was not begun.' : 'Another attempt is on its way.');
            }

            ['date' => $date, 'route' => $route] = $data = PeriodQueries::decode($sent->data);
            $this->log($db, $row, 'posted', ['reference' => $reference, 'date' => $date], attempt: $attempt);
            $this->review($db, $row, null, []);

            if (isset($data['decision'])) {
                // The entry exists after all, so the decision it followed does not count as undone.
                $db->table(PeriodQueries::DECISIONS)->where('id', $data['decision'])->where('outcome', self::OUTCOMES[AgentDecisions::UNDO])
                    ->update(['outcome' => null, 'closed_at' => null, 'closed_by' => null, 'closed_reason' => null]);
            }

            return $this->update($db, $row, ['status' => PostingRecord::POSTED, 'attempt' => $attempt, 'reference' => $reference, 'review_code' => null, 'rejection_open' => false,
                'undecided' => false, 'held_until' => null, 'decision_id' => $data['decision'] ?? null,
                'route' => $route, 'route_date' => $route === PostingRecord::ADJUSTMENT ? self::json($date) : null]);
        });
    }

    /**
     * The accounting system refused the entry because of its period, although the check let it pass. The source's dates
     * stay; a person decides. A report about an earlier attempt changes nothing.
     *
     * @param string $reason its answer, as a code or text without personal data
     * @throws PeriodException STATE for a posting that is not on its way
     */
    public function rejected(string $id, string $key, string $reason): PostingRecord
    {
        return $this->on($id, function (DbConnection $db, object $ledger, object $row) use ($key, $reason): object {
            if (!$this->current($row, $key)) {
                return $row;
            }

            $reason = trim(SecretMask::redact($reason, 500));
            $date = PeriodQueries::postingDate($row)->date;
            $this->log($db, $row, 'rejected', ['date' => $date], reason: $reason);

            // The decision it followed did not hold; the log keeps it.
            return $this->evaluate($db, $ledger, $this->update($db, $row, ['status' => PostingRecord::WAITING, 'attempt' => (int) $row->attempt + 1, 'rejection' => $reason,
                'rejected_date' => $date, 'rejected_at' => Timestamp::format(Carbon::now()), 'rejection_open' => true,
                ...self::NO_DECISION]));
        });
    }

    /**
     * The entry is proven not to exist, for a reason other than its period, and the write is over: the next attempt
     * gets a new key. Do not call it for an unknown outcome, nor for a request that may be sent again under its key.
     *
     * @throws PeriodException STATE for a posting that is not on its way
     */
    public function notPosted(string $id, string $key, string $reason): PostingRecord
    {
        return $this->on($id, function (DbConnection $db, object $ledger, object $row) use ($key, $reason): object {
            if (!$this->current($row, $key)) {
                return $row;
            }

            $this->log($db, $row, 'not_posted', [], reason: trim(SecretMask::redact($reason, 500)));

            return $this->evaluate($db, $ledger, $this->update($db, $row, ['status' => PostingRecord::WAITING, 'attempt' => (int) $row->attempt + 1]));
        });
    }

    /**
     * Carries out an operator's decision on an open review.
     *
     * @param string $action one of PeriodReviews' actions for the review
     * @param array<string, string|bool> $inputs `date`, `reference` and `evidence`, as the action asks for
     * @throws ReviewException the review is not open any more, the decision does not fit it, or an agent takes one for people only
     * @internal for PeriodReviews, behind the admin layer's permission check
     */
    public function decide(int $reviewId, string $action, string $actor, string $reason, array $inputs): PostingRecord
    {
        $posting = $this->db()->table(PeriodQueries::REVIEWS . ' as r')->join(PeriodQueries::POSTINGS . ' as p', 'p.id', '=', 'r.posting_id')->where('r.id', $reviewId)->value('p.uuid')
            ?? throw new ReviewException("Period review {$reviewId} is unknown.");

        return $this->on((string) $posting, function (DbConnection $db, object $ledger, object $row) use ($reviewId, $action, $actor, $reason, $inputs): object {
            $review = $db->table(PeriodQueries::REVIEWS)->where('id', $reviewId)->whereNull('closed_at')->lockForUpdate()->first()
                ?? throw new ReviewException("Period review {$reviewId} is closed or replaced by a newer one.");

            if (!in_array($action, PeriodReviews::actionsOf((string) $review->code, (bool) $row->adjustable), true)) {
                throw new ReviewException('This decision does not fit the review.');
            }

            $agent = self::agent($actor);

            if ($agent && PeriodReviews::peopleOnly($action, PeriodQueries::undone($db, [$row], true) !== [])) {
                throw new ReviewException($action === PeriodReviews::POST_ORIGINAL ? 'Only a person decides to post on the original day.'
                    : 'A person undid what an agent decided about this posting, so only a person decides about it now.');
            }

            $reason = trim(SecretMask::redact($reason, 500));
            $evidence = trim(SecretMask::redact((string) ($inputs['evidence'] ?? ''), 500));
            $reference = trim((string) ($inputs['reference'] ?? ''));

            if ($action === PeriodReviews::LINK_EXTERNAL ? !EventValidator::boundedString($reference, 1, 191) : $evidence === '') {
                throw new ReviewException('The decision needs its evidence: the number of the entry, or who confirmed the period and where.');
            }

            $date = match ($action) {
                PeriodReviews::POST_ORIGINAL => null,
                PeriodReviews::POST_ADJUSTMENT => $this->chosen($db, $ledger, $row, (string) ($inputs['date'] ?? '')),
                default => $this->entered($db, $ledger, $row, (string) ($inputs['date'] ?? '')),
            };

            if ($action === PeriodReviews::POST_ORIGINAL && $this->queries->check($db, $ledger, PeriodQueries::postingDate($row), true)->locked()) {
                throw new ReviewException('The accounting system still reports the period as locked. Once it is open there, the next report lets the posting go.');
            }

            $who = ['actor' => mb_substr($actor, 0, 191), 'reason' => $reason === '' ? null : $reason];
            $evidence = $evidence === '' ? null : $evidence;
            $this->log($db, $row, 'decided', ['action' => $action, 'code' => $review->code, 'date' => $date?->toArray(), 'evidence' => $evidence]
                + ($action === PeriodReviews::LINK_EXTERNAL ? ['reference' => $reference] : []), $who['actor'], $who['reason']);
            $db->table(PeriodQueries::REVIEWS)->where('id', $review->id)->update(['closed_at' => Carbon::now(), 'action' => $action] + $who);
            $byAgent = $agent && self::tracks($row);
            $decision = !$byAgent ? null : $db->table(PeriodQueries::DECISIONS)->insertGetId(['posting_id' => $row->id, 'action' => $action, 'code' => $review->code,
                'rejection_open' => (bool) $row->rejection_open, 'route_date' => $date === null ? null : self::json($date->toArray()),
                'reference' => $action === PeriodReviews::LINK_EXTERNAL ? $reference : null, 'evidence' => $evidence]
                + RowTimes::at(PeriodQueries::DECISIONS, 'decided_at', Carbon::now(), true) + $who);
            $row = $this->update($db, $row, $who + ['evidence' => $evidence, 'rejection_open' => false, 'review_code' => null, 'undecided' => false, 'decision_id' => $decision,
                'held_until' => $byAgent && $action === PeriodReviews::POST_ADJUSTMENT ? $this->queries->holdUntil() : null,
                'route_date' => $date === null ? null : self::json($date->toArray())] + match ($action) {
                    PeriodReviews::POST_ORIGINAL => ['route' => PostingRecord::ORIGINAL],
                    PeriodReviews::POST_ADJUSTMENT => ['route' => PostingRecord::ADJUSTMENT],
                    default => ['route' => PostingRecord::EXTERNAL, 'status' => PostingRecord::EXTERNAL, 'reference' => $reference],
                });
            $row = $this->evaluate($db, $ledger, $row);
            $this->wake($db, [$row]);

            return $row;
        });
    }

    /**
     * A person confirms or undoes what an agent decided. Repeating the same changes nothing.
     *
     * @param string $action AgentDecisions::CONFIRM or UNDO
     * @return string the action the agent had taken
     * @throws ReviewException for an agent, for a decision settled the other way, and for an undo while the entry exists or may exist
     * @internal for AgentDecisions, behind the admin layer's permission check
     */
    public function settle(int $decisionId, string $action, string $actor, string $reason): string
    {
        $outcome = self::OUTCOMES[$action] ?? throw new ReviewException('What an agent decided is confirmed or undone only.');

        if (self::agent($actor)) {
            throw new ReviewException('Only a person confirms or undoes what an agent decided.');
        }

        // Neither the posting nor the action of a decision ever changes.
        $known = $this->db()->table(PeriodQueries::DECISIONS . ' as d')->join(PeriodQueries::POSTINGS . ' as p', 'p.id', '=', 'd.posting_id')->where('d.id', $decisionId)
            ->first(['p.uuid', 'd.action']) ?? throw new ReviewException("Decision {$decisionId} is unknown.");

        $this->on((string) $known->uuid, function (DbConnection $db, object $ledger, object $row) use ($decisionId, $action, $outcome, $actor, $reason): object {
            $decision = $db->table(PeriodQueries::DECISIONS)->where('id', $decisionId)->lockForUpdate()->first();

            if ($decision->closed_at !== null) {
                return $decision->outcome === $outcome ? $row : throw new ReviewException("The decision is already {$decision->outcome}.");
            }

            $state = AgentDecisions::stateOf($decisionId, $row);

            if ($action === AgentDecisions::UNDO && !in_array($state, AgentDecisions::UNDOABLE, true)) {
                throw new ReviewException(match ($state) {
                    AgentDecisions::POSTED => "The entry {$row->reference} is posted and cannot be undone here. Correct it with a counter-entry in the accounting system.",
                    AgentDecisions::SENDING => 'The entry is on its way and may exist already, so it cannot be undone here. Once it is posted, correct it with a counter-entry in the accounting system.',
                    default => 'The decision is not in effect any more, so there is nothing to undo.',
                });
            }

            $who = mb_substr($actor, 0, 191);
            $reason = trim(SecretMask::redact($reason, 500));
            $reason = $reason === '' ? null : $reason;
            $this->log($db, $row, $outcome, ['decision' => $decisionId, 'action' => $decision->action, 'state' => $state], $who, $reason);
            $db->table(PeriodQueries::DECISIONS)->where('id', $decisionId)->update(['outcome' => $outcome, 'closed_at' => Carbon::now(), 'closed_by' => $who, 'closed_reason' => $reason]);

            if ($action === AgentDecisions::UNDO) {
                return $this->evaluate($db, $ledger, $this->update($db, $row, ['status' => PostingRecord::WAITING, 'reference' => null,
                    'rejection_open' => (bool) $decision->rejection_open, 'undecided' => true, ...self::NO_DECISION]));
            }

            if ($state !== AgentDecisions::HELD) {
                return $row;
            }

            $row = $this->evaluate($db, $ledger, $this->update($db, $row, ['held_until' => null]));
            $this->wake($db, [$row]);

            return $row;
        });

        return (string) $known->action;
    }

    /**
     * Checks the next postings of a ledger that wait because nobody knows its period, in one transaction, and wakes the
     * deliveries of those that go on. Only while a person's standing answer is there.
     *
     * @param int $after the last posting checked before
     * @return int|null the last one checked now; null when none is left
     * @internal for StandingAnswers
     */
    public function recheckUnknown(int $ledgerId, int $after, int $limit): ?int
    {
        return $this->db()->transaction(function (DbConnection $db) use ($ledgerId, $after, $limit): ?int {
            $ledger = $db->table(PeriodQueries::LEDGERS)->where('id', $ledgerId)->lockForUpdate()->first();

            if (($ledger->answer_id ?? null) === null) {
                return null;
            }

            $rows = $db->table(PeriodQueries::POSTINGS)->where('ledger_id', $ledgerId)->where('status', PostingRecord::WAITING)->where('review_code', self::UNKNOWN)
                ->where('id', '>', $after)->orderBy('id')->limit($limit)->lockForUpdate()->get()->all();
            $checked = array_map(fn (object $row) => $this->evaluate($db, $ledger, $row), $rows);
            $this->wake($db, array_filter($checked, static fn (object $row) => $row->status === PostingRecord::READY));

            return count($rows) < $limit ? null : (int) end($rows)->id;
        });
    }

    /** The day a person chose for an adjustment. */
    private function chosen(DbConnection $db, object $ledger, object $row, string $day): AccountingDate
    {
        $original = AccountingDates::fromArray(PeriodQueries::decode($row->dates))->posting;

        if (!DocumentDates::date($day) || $day <= $original->date) {
            throw new ReviewException("An adjustment is posted on a later day than {$original->date}.");
        }

        $date = new AccountingDate($day, $original->timeZone, 'operator', AccountingDate::ENTERED);

        if ($this->queries->check($db, $ledger, $date, true)->locked()) {
            throw new ReviewException("The period of {$day} is locked too. Choose a day in an open period.");
        }

        return $date;
    }

    /** The day of the accountant's own entry, in the time zone of the books; null when not given. */
    private function entered(DbConnection $db, object $ledger, object $row, string $day): ?AccountingDate
    {
        if ($day === '') {
            return null;
        }

        if (!DocumentDates::date($day)) {
            throw new ReviewException('The posting date of the entry is a calendar date YYYY-MM-DD.');
        }

        $zone = AccountingDates::fromArray(PeriodQueries::decode($row->dates))->posting->timeZone
            ?? ($ledger->report_id === null ? null : $db->table(PeriodQueries::REPORTS)->where('id', $ledger->report_id)->lockForUpdate()->value('time_zone'));

        if ($zone === null) {
            throw new ReviewException('The time zone of the books is not known yet, so the date cannot be kept. Leave it empty and write it in the reference or the reason.');
        }

        return new AccountingDate($day, (string) $zone, 'operator', AccountingDate::ENTERED);
    }

    /** Checks a posting that is not on its way or settled, and opens, replaces or closes its review. */
    private function evaluate(DbConnection $db, object $ledger, object $row): object
    {
        if (!in_array($row->status, [PostingRecord::READY, PostingRecord::WAITING], true)) {
            return $row;
        }

        $date = PeriodQueries::postingDate($row);
        $missing = AccountingDates::fromArray(PeriodQueries::decode($row->dates))->missing(PeriodQueries::decode($row->required));
        $check = $date === null ? new PeriodCheck(Period::UNKNOWN) : $this->queries->check($db, $ledger, $date, true);
        $asks = !$row->refuses_locked && $row->route === null;
        $check = $date === null || !$asks || $missing !== [] || $row->rejection_open ? $check : $this->queries->answered($db, $ledger, $row, $date, $check);
        $day = ['posting_date' => $date?->date, 'time_zone' => $date?->timeZone];
        [$code, $findings] = match (true) {
            $missing !== [] => [self::DATE_MISSING, ['missing' => implode(', ', $missing)]],
            (bool) $row->rejection_open => [self::REFUSED, $day + ['refused_date' => $row->rejected_date, 'refusal' => $row->rejection, 'refused_at' => $row->rejected_at]],
            // Also after a decision: this report is newer, or the decision would have been refused.
            $check->locked() => [self::LOCKED, $day + ['locked_from' => $check->period?->from, 'locked_until' => $check->period?->until]],
            !$check->open() && $asks && $check->answer === null => [self::UNKNOWN, $day + ['why' => $check->why]],
            (bool) ($row->undecided ?? false) => [self::UNDONE, $day],
            PeriodQueries::held($row) => [self::HELD, []],
            default => [null, []],
        };
        $this->review($db, $row, $code === self::HELD ? null : $code, array_filter($findings, static fn ($v) => $v !== null));

        return $this->update($db, $row, ['status' => $code === null ? PostingRecord::READY : PostingRecord::WAITING, 'review_code' => $code, 'period' => self::json([
            'state' => $check->state, 'why' => $check->why, 'period' => $check->period?->toArray(), 'checked_at' => $check->checkedAt, 'source' => $check->source]
            + ($check->answer === null ? [] : ['answer' => $check->answer]))]);
    }

    /** @param array<string, string> $findings */
    private function review(DbConnection $db, object $row, ?string $code, array $findings): void
    {
        $open = $db->table(PeriodQueries::REVIEWS)->where('posting_id', $row->id)->whereNull('closed_at')->lockForUpdate()->first();
        $hash = Jcs::hash($findings);

        if ($open !== null && $open->code === $code && $open->findings_hash === $hash) {
            return;
        }

        if ($open !== null) {
            $db->table(PeriodQueries::REVIEWS)->where('id', $open->id)->update(['closed_at' => Carbon::now(), 'action' => $code === null ? 'cleared' : 'replaced', 'actor' => 'system']);
        }

        if ($code !== null) {
            $db->table(PeriodQueries::REVIEWS)->insert(['posting_id' => $row->id, 'code' => $code, 'findings' => self::json($findings), 'findings_hash' => $hash]
                + RowTimes::at(PeriodQueries::REVIEWS, 'opened_at', Carbon::now()));
        }
    }

    private function assertDocument(DbConnection $db, PostingPlan $plan, ?object $row): void
    {
        if ($plan->documentId === null || $row?->document_id === $plan->documentId) {
            return;
        }

        if ($row?->document_id !== null) {
            throw new PeriodException(PeriodException::STATE, 'The posting already has another document.');
        }

        if (!$db->table('afina_documents')->where('uuid', $plan->documentId)->exists()) {
            throw new PeriodException(PeriodException::UNKNOWN, "No document {$plan->documentId}.");
        }
    }

    /**
     * @param \Closure(DbConnection, object, object): object $change
     * @throws PeriodException UNKNOWN
     */
    private function on(string $id, \Closure $change): PostingRecord
    {
        return $this->db()->transaction(function (DbConnection $db) use ($id, $change) {
            // Neither the ledger nor the id of a posting ever changes, so they can be read before the locks.
            $known = $db->table(PeriodQueries::POSTINGS)->where('uuid', $id)->first(['id', 'ledger_id']) ?? throw new PeriodException(PeriodException::UNKNOWN, "No posting {$id}.");
            $ledger = $db->table(PeriodQueries::LEDGERS)->where('id', $known->ledger_id)->lockForUpdate()->first();

            return $this->record($db, $ledger, $change($db, $ledger, $this->row($db, (int) $known->id)));
        });
    }

    /** Whether the key is that of the attempt on its way; false for an earlier one. */
    private function current(object $row, string $key): bool
    {
        if ($this->attempt($row, $key) < (int) $row->attempt) {
            return false;
        }

        return $row->status === PostingRecord::SENDING ? true : throw new PeriodException(PeriodException::STATE, "Posting {$row->event_key} is {$row->status}, not on its way.");
    }

    private function attempt(object $row, string $key): int
    {
        $number = str_starts_with($key, $row->uuid . ':') ? substr($key, strlen($row->uuid) + 1) : '';

        return ctype_digit($number) && strlen($number) < 10 && (int) $number <= (int) $row->attempt ? (int) $number
            : throw new PeriodException(PeriodException::STATE, 'The key is not one of this posting.');
    }

    private function ledger(DbConnection $db, Ledger $ledger): object
    {
        $identity = PeriodQueries::identity($ledger);
        $row = $db->table(PeriodQueries::LEDGERS)->where($identity)->lockForUpdate()->first();

        if ($row === null) {
            // insertOrIgnore: a concurrent first report does not abort the caller's transaction on PostgreSQL.
            $db->table(PeriodQueries::LEDGERS)->insertOrIgnore($identity + ['created_at' => Carbon::now(), 'updated_at' => Carbon::now()]);
            $row = $db->table(PeriodQueries::LEDGERS)->where($identity)->lockForUpdate()->first();
        }

        return $row;
    }

    private function row(DbConnection $db, int $id): object
    {
        return $db->table(PeriodQueries::POSTINGS)->where('id', $id)->lockForUpdate()->first();
    }

    private function record(DbConnection $db, object $ledger, object $row): PostingRecord
    {
        return $this->queries->hydrate($row, $ledger, PeriodQueries::undone($db, [$row], true) !== []);
    }

    /** @param array<string, mixed> $columns */
    private function update(DbConnection $db, object $row, array $columns): object
    {
        $columns = self::tracks($row) ? $columns : array_diff_key($columns, ['undecided' => true, 'held_until' => true, 'decision_id' => true]);
        $db->table(PeriodQueries::POSTINGS)->where('id', $row->id)->update($columns + ['updated_at' => Carbon::now()]);

        return $this->row($db, (int) $row->id);
    }

    /** @param array<string, mixed> $data */
    private function log(DbConnection $db, object $row, string $event, array $data, ?string $actor = null, ?string $reason = null, ?int $attempt = null): void
    {
        $db->table(PeriodQueries::LOG)->insert(['posting_id' => $row->id, 'event' => $event, 'attempt' => $attempt ?? (int) $row->attempt, 'data' => self::json($data),
            'actor' => $actor, 'reason' => $reason === '' ? null : $reason]
            + RowTimes::at(PeriodQueries::LOG, 'created_at', Carbon::now(), true));
    }

    /** Whether the migration that keeps agents' decisions has run; the outcome of a write must be recorded before that too. */
    private static function tracks(object $row): bool
    {
        return property_exists($row, 'decision_id');
    }

    private static function agent(string $actor): bool
    {
        return DecisionEvidence::roleOf($actor) === DecisionEvidence::AGENT;
    }

    /** @param array<object> $rows whose orders' parked deliveries become due */
    private function wake(DbConnection $db, array $rows): void
    {
        $keys = [];

        foreach ($rows as $row) {
            foreach (PeriodQueries::decode($row->orders) as $order) {
                $keys[] = Subject::of($order)->key();
            }
        }

        $keys = array_unique($keys);
        sort($keys);

        foreach ($keys as $key) {
            Parking::wakeKey($db, $key, Carbon::now());
        }
    }

    /**
     * @param list<DocumentDeadline|Subject> $items
     * @return list<array<string, mixed>>
     */
    private static function arrays(array $items): array
    {
        return array_map(static fn (DocumentDeadline|Subject $item) => $item->toArray(), $items);
    }

    /** @param array<array-key, mixed> $value */
    private static function json(array $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private function db(): DbConnection
    {
        return DB::connection($this->connection);
    }
}
