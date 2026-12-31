<?php

namespace Elcreator\aFina\Periods;

use Carbon\Carbon;
use Elcreator\aFina\Delivery\Subject;
use Elcreator\aFina\Documents\DocumentDeadline;
use Elcreator\aFina\Events\Timestamp;
use Illuminate\Database\Connection as DbConnection;
use Illuminate\Support\Facades\DB;
use Elcreator\aFina\Support\EventTime;
use Elcreator\aFina\Support\RowTimes;

/** Reads what accounting systems reported about their periods, and the postings checked against it. */
final class PeriodQueries
{
    public const LEDGERS = 'afina_period_ledgers';
    public const REPORTS = 'afina_period_reports';
    public const POSTINGS = 'afina_postings';
    public const LOG = 'afina_posting_log';
    public const REVIEWS = 'afina_posting_reviews';
    /** What agents decided and a person has to confirm or undo. */
    public const DECISIONS = 'afina_posting_decisions';
    /** Persons' standing answers for ledgers whose system tells nothing, see StandingAnswers. */
    public const ANSWERS = 'afina_period_answers';
    /** The outcome of a decision that a person undid. It outlasts what people decide afterwards. */
    public const UNDONE = 'undone';

    private const MAX_HOLD_HOURS = 720;

    /**
     * @param int $openMinutes how long an `open` answer is relied on; a locked one holds until a newer report
     * @param int $holdHours how long an adjustment decided by an agent is held before it is sent; 0 holds none
     */
    public function __construct(private int $openMinutes = 60, private ?string $connection = null, private int $holdHours = PeriodRegistry::AGENT_HOLD_HOURS)
    {
    }

    /** @param array<string, mixed> $settings the `periods` config section */
    public static function fromSettings(array $settings): self
    {
        // Not a number of hours: the default, so a mistake never turns the hold off.
        $hold = filter_var($settings['agent_adjustment_hold_hours'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);

        return new self(max(1, (int) ($settings['open_valid_minutes'] ?? 60)), holdHours: $hold === false ? PeriodRegistry::AGENT_HOLD_HOURS : min($hold, self::MAX_HOLD_HOURS));
    }

    /** @internal until when an adjustment that an agent decides now is held; null when none is */
    public function holdUntil(): ?string
    {
        return $this->holdHours < 1 ? null : Timestamp::format(Carbon::now()->addHours($this->holdHours));
    }

    /** @internal whether the posting is held now, so that a person can still undo what an agent decided */
    public static function held(object $row): bool
    {
        return ($row->held_until ?? null) !== null && $row->held_until > Timestamp::format(Carbon::now());
    }

    /** Whether a day can be posted to the ledger, by the newest report. Unknown is not open. */
    public function state(Ledger $ledger, AccountingDate $date): PeriodCheck
    {
        $row = $this->ledger($ledger);

        return $row === null ? new PeriodCheck(Period::UNKNOWN, PeriodCheck::NO_REPORT) : $this->check($this->db(), $row, $date);
    }

    /** @return list<Period> the periods of the newest report, in its order; empty when nothing was reported */
    public function periods(Ledger $ledger): array
    {
        $reportId = $this->ledger($ledger)?->report_id;

        return $reportId === null ? [] : self::periodsOf($this->db()->table(self::REPORTS)->where('id', $reportId)->first());
    }

    /** A posting by its id. */
    public function find(string $id): ?PostingRecord
    {
        return $this->records(static fn ($q) => $q->where('uuid', $id))[0] ?? null;
    }

    /** A posting by what its connector calls it. */
    public function findByEvent(Ledger $ledger, string $eventKey): ?PostingRecord
    {
        $row = $this->ledger($ledger);

        return $row === null ? null : $this->records(static fn ($q) => $q->where('ledger_id', $row->id)->where('event_key', $eventKey))[0] ?? null;
    }

    /** @return list<PostingRecord> the postings of an aFina document, oldest first */
    public function forDocument(string $documentId): array
    {
        return $this->records(static fn ($q) => $q->where('document_id', $documentId));
    }

    /** @return list<array{event: string, attempt: int, data: array<string, mixed>, actor: ?string, reason: ?string, at: string, zone: ?string, zone_from: ?string}> what happened to a posting, oldest first */
    public function history(string $id): array
    {
        $postingId = $this->db()->table(self::POSTINGS)->where('uuid', $id)->value('id');
        $rows = $postingId === null ? [] : $this->db()->table(self::LOG)->where('posting_id', $postingId)->orderBy('id')->get()->all();

        return array_map(static fn (object $row) => ['event' => (string) $row->event, 'attempt' => (int) $row->attempt, 'data' => self::decode($row->data),
            'actor' => $row->actor, 'reason' => $row->reason, 'at' => Timestamp::format(RowTimes::told($row, 'created_at', EventTime::zoneOf($row))),
            'zone' => $row->day_zone ?? null, 'zone_from' => $row->day_zone_from ?? null], $rows);
    }

    /**
     * @internal
     * @param bool $lock a locking read: within the registry's transaction an older snapshot could miss a newer report
     */
    public function check(DbConnection $db, object $ledger, AccountingDate $date, bool $lock = false): PeriodCheck
    {
        $shared = static fn ($q) => $q->sharedLock();
        $report = $ledger->report_id === null ? null : $db->table(self::REPORTS)->where('id', $ledger->report_id)->when($lock, $shared)->first();

        if ($report === null) {
            return new PeriodCheck(Period::UNKNOWN, PeriodCheck::NO_REPORT);
        }

        $answer = static fn (string $state, ?string $why = null, ?Period $period = null): PeriodCheck
            => new PeriodCheck($state, $why, $period, (string) $report->checked_at, (string) $report->source);
        $periods = self::periodsOf($report);
        $found = [];

        // In a zone where it begins or ends at another moment the day touches its neighbours: it has a state only when they share it.
        foreach ($date->sameMidnightIn((string) $report->time_zone) ? [0] : [0, -1, 1] as $offset) {
            $found[] = self::covering($periods, (new \DateTimeImmutable($date->date, new \DateTimeZone('UTC')))->modify("{$offset} days")->format('Y-m-d'));
        }

        $period = $found[0];
        $state = $period->state ?? Period::UNKNOWN;

        foreach ($found as $other) {
            if (($other->state ?? Period::UNKNOWN) !== $state) {
                return $answer(Period::UNKNOWN, PeriodCheck::OTHER_ZONE);
            }
        }

        if ($state !== Period::OPEN) {
            return $answer($state, $state === Period::UNKNOWN ? PeriodCheck::NOT_COVERED : null, $period);
        }

        $refused = $db->table(self::POSTINGS)->where('ledger_id', $ledger->id)->where('rejected_date', $date->date)
            ->where('rejected_at', '>=', $report->checked_at)->when($lock, $shared)->first(['id']) !== null;
        $stale = (string) $report->checked_at < Timestamp::format(Carbon::now()->subMinutes($this->openMinutes));

        return $refused || $stale ? $answer(Period::UNKNOWN, $refused ? PeriodCheck::REFUSED_SINCE : PeriodCheck::STALE, $period) : $answer(Period::OPEN, null, $period);
    }

    /**
     * @internal the check of an undecided posting, with the standing answer of its ledger when that covers it
     *
     * Covered is only that the accounting system tells nothing: no report, or one without any open or locked period. Not
     * covered: a report that leaves this day out, is too old or meets a lock in another zone, since that system does tell;
     * a day on which it ever refused a posting of the ledger; and a posting that only people decide about.
     */
    public function answered(DbConnection $db, object $ledger, object $posting, AccountingDate $date, PeriodCheck $check): PeriodCheck
    {
        $id = $ledger->answer_id ?? null; // no such column before the migration

        if ($id === null || $check->state !== Period::UNKNOWN || !in_array($check->why, [PeriodCheck::NO_REPORT, PeriodCheck::NOT_COVERED], true)) {
            return $check;
        }

        if ($check->why === PeriodCheck::NOT_COVERED) {
            foreach (self::periodsOf($db->table(self::REPORTS)->where('id', $ledger->report_id)->sharedLock()->first()) as $period) {
                if ($period->state !== Period::UNKNOWN) {
                    return $check;
                }
            }
        }

        if (self::undone($db, [$posting], true) !== []) {
            return $check;
        }

        // The log, not rejected_date alone: a posting refused on two days keeps only the later one there.
        $refused = $db->table(self::LOG . ' as l')->join(self::POSTINGS . ' as p', 'p.id', '=', 'l.posting_id')->where('p.ledger_id', $ledger->id)->whereNotNull('p.rejected_date')
            ->where('l.event', 'rejected')->where('l.data', json_encode(['date' => $date->date], JSON_THROW_ON_ERROR))->sharedLock()->first(['l.id']) !== null;

        return new PeriodCheck($check->state, $refused ? PeriodCheck::REFUSED_SINCE : $check->why, $check->period, $check->checkedAt, $check->source, $refused ? null : (int) $id);
    }

    /**
     * @internal the postings on which a person undid an agent's decision, whoever decided since: only people decide about these
     * @param list<object> $rows
     * @param bool $lock a locking read, as for check()
     * @return list<int> their ids
     */
    public static function undone(DbConnection $db, array $rows, bool $lock = false): array
    {
        // Without the column the migration has not run, and there is no table to ask.
        $ids = array_column(array_filter($rows, static fn (object $row) => property_exists($row, 'decision_id')), 'id');

        return $ids === [] ? [] : array_map(intval(...), $db->table(self::DECISIONS)->whereIn('posting_id', $ids)->where('outcome', self::UNDONE)
            ->when($lock, static fn ($q) => $q->sharedLock())->pluck('posting_id')->all());
    }

    /**
     * @internal
     * @param bool $undone whether undone() has the posting
     */
    public function hydrate(object $row, object $ledger, bool $undone): PostingRecord
    {
        $dates = AccountingDates::fromArray(self::decode($row->dates));
        $period = self::decode($row->period);

        return new PostingRecord(
            (string) $row->uuid,
            self::ledgerOf($ledger),
            (string) $row->event_key, (string) $row->purpose, (string) $row->status, $dates,
            self::postingDate($row),
            "{$row->uuid}:{$row->attempt}",
            new PeriodCheck($period['state'], $period['why'], $period['period'] === null ? null : Period::fromArray($period['period']), $period['checked_at'], $period['source'],
                $period['answer'] ?? null),
            $row->route, $row->review_code, $row->actor, $row->reason, $row->evidence, $row->reference, $row->rejection, $row->rejected_at,
            array_map(DocumentDeadline::fromArray(...), self::decode($row->deadlines)),
            (bool) $row->adjustable, $row->document_id, Subject::list(self::decode($row->orders)),
            self::held($row) ? (string) $row->held_until : null, isset($row->decision_id) ? (int) $row->decision_id : null,
            $undone,
        );
    }

    /** @internal the day a person chose, else the source's; for the accountant's own entry only a day that was told */
    public static function postingDate(object $row): ?AccountingDate
    {
        if ($row->route_date !== null) {
            return AccountingDate::fromArray(self::decode($row->route_date));
        }

        return $row->status === PostingRecord::EXTERNAL ? null : AccountingDates::fromArray(self::decode($row->dates))->posting;
    }

    /**
     * @internal
     * @return array<array-key, mixed>
     */
    public static function decode(?string $json): array
    {
        return $json === null ? [] : json_decode($json, true, 16, JSON_THROW_ON_ERROR);
    }

    /**
     * @internal
     * @return array<string, string>
     */
    public static function identity(Ledger $ledger): array
    {
        return ['provider' => $ledger->provider, 'connection_id' => $ledger->connectionId, 'environment' => $ledger->environment,
            'entity' => $ledger->entity, 'ledger' => $ledger->ledger];
    }

    /** @internal the ledger of a stored row */
    public static function ledgerOf(object $row): Ledger
    {
        return new Ledger((string) $row->provider, (string) $row->environment, (string) $row->entity, (string) $row->ledger, (string) $row->connection_id);
    }

    /**
     * The strictest period of the day.
     *
     * @param list<Period> $periods
     */
    private static function covering(array $periods, string $day): ?Period
    {
        foreach (Period::STATES as $state) {
            foreach ($periods as $period) {
                if ($period->state === $state && $period->covers($day)) {
                    return $period;
                }
            }
        }

        return null;
    }

    /** @return list<Period> */
    private static function periodsOf(object $report): array
    {
        return array_map(Period::fromArray(...), self::decode($report->periods));
    }

    private function ledger(Ledger $ledger): ?object
    {
        return $this->db()->table(self::LEDGERS)->where(self::identity($ledger))->first();
    }

    /**
     * @param \Closure(\Illuminate\Database\Query\Builder): mixed $scope
     * @return list<PostingRecord>
     */
    private function records(\Closure $scope): array
    {
        $query = $this->db()->table(self::POSTINGS);
        $scope($query);
        $rows = $query->orderBy('id')->get()->all();
        $ledgers = $this->db()->table(self::LEDGERS)->whereIn('id', array_unique(array_column($rows, 'ledger_id')))->get()->keyBy('id');
        $undone = self::undone($this->db(), $rows);

        return array_map(fn (object $row) => $this->hydrate($row, $ledgers[$row->ledger_id], in_array((int) $row->id, $undone, true)), $rows);
    }

    private function db(): DbConnection
    {
        return DB::connection($this->connection);
    }
}
