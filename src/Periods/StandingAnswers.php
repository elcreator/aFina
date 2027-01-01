<?php

namespace Elcreator\aFina\Periods;

use Carbon\Carbon;
use Elcreator\aFina\Advice\DecisionEvidence;
use Elcreator\aFina\Events\Timestamp;
use Elcreator\aFina\Security\SecretMask;
use Elcreator\aFina\Support\EventTime;
use Elcreator\aFina\Support\RowTimes;
use Illuminate\Database\Connection as DbConnection;
use Illuminate\Support\Facades\DB;

/**
 * "Open until I say otherwise": a person's answer for one ledger whose accounting system does not tell its periods. It has
 * no end date and answers only that nobody knows, see PeriodQueries::answered(). One ledger has at most one that stands; the
 * locked ledger row names it, so every check of a posting reads it anew. Each act is a row of its own and never changes.
 *
 * @internal behind the admin layer's permission check
 */
final class StandingAnswers
{
    public const GIVEN = 'given';
    public const WITHDRAWN = 'withdrawn';

    /** Postings checked in one transaction. */
    public const BATCH = 100;

    private const HISTORY_SHOWN = 20;

    public function __construct(private PeriodRegistry $registry, private ?string $connection = null)
    {
    }

    public function installed(): bool
    {
        return $this->db()->getSchemaBuilder()->hasColumn(PeriodQueries::LEDGERS, 'answer_id');
    }

    /**
     * Gives the answer and lets the postings go that waited only for it. While one stands, a repeated call adds none and
     * finishes what an interrupted one left.
     *
     * @param int $seen the newest act on the ledger that the person was shown, 0 for none: a late click never gives an
     *        answer again that was withdrawn meanwhile
     * @return array{answer: int, given: bool} the answer that stands, and whether this call gave it
     * @throws PeriodException PEOPLE_ONLY, UNKNOWN or STATE
     */
    public function give(int $ledgerId, int $seen, string $actor, string $reason): array
    {
        $this->person($actor);
        $result = $this->db()->transaction(function (DbConnection $db) use ($ledgerId, $seen, $actor, $reason): array {
            $ledger = $this->ledger($db, $ledgerId);

            if ($ledger->answer_id !== null) {
                return ['answer' => (int) $ledger->answer_id, 'given' => false];
            }

            if ((int) $db->table(PeriodQueries::ANSWERS)->where('ledger_id', $ledgerId)->orderByDesc('id')->lockForUpdate()->value('id') !== $seen) {
                throw new PeriodException(PeriodException::STATE, 'The answer for this ledger changed since the page was shown. Read it again.');
            }

            $id = $this->record($db, $ledgerId, self::GIVEN, null, $actor, $reason);
            $db->table(PeriodQueries::LEDGERS)->where('id', $ledgerId)->update(['answer_id' => $id, 'updated_at' => Carbon::now()]);

            return ['answer' => $id, 'given' => true];
        });
        $this->recheck($ledgerId, $actor);

        return $result;
    }

    /**
     * Withdraws the answer: from then on each posting asks again, also one that is ready and not begun. What is on its way
     * or posted stays as it is.
     *
     * @return bool false when it was withdrawn already
     * @throws PeriodException PEOPLE_ONLY, UNKNOWN or STATE
     */
    public function withdraw(int $answerId, string $actor, string $reason): bool
    {
        $this->person($actor);

        return $this->db()->transaction(function (DbConnection $db) use ($answerId, $actor, $reason): bool {
            // An act never changes, so it can be read before the lock.
            $ledgerId = $db->table(PeriodQueries::ANSWERS)->where('id', $answerId)->where('event', self::GIVEN)->value('ledger_id')
                ?? throw new PeriodException(PeriodException::UNKNOWN, "No answer {$answerId}.");

            // Another one may stand by now: a late click never withdraws that.
            if ((int) $this->ledger($db, (int) $ledgerId)->answer_id !== $answerId) {
                return false;
            }

            $this->record($db, (int) $ledgerId, self::WITHDRAWN, $answerId, $actor, $reason);
            $db->table(PeriodQueries::LEDGERS)->where('id', $ledgerId)->update(['answer_id' => null, 'updated_at' => Carbon::now()]);

            return true;
        });
    }

    /**
     * Checks the postings of a ledger that wait because nobody knows, while its answer stands; a batch per transaction.
     *
     * @throws PeriodException PEOPLE_ONLY or STATE
     */
    public function recheck(int $ledgerId, string $actor): void
    {
        $this->person($actor);
        $after = 0;

        while ($after !== null) {
            $after = $this->registry->recheckUnknown($ledgerId, $after, self::BATCH);
        }
    }

    /**
     * The ledgers with what stands for them and what happened, for the manager. Without a limit all of them.
     *
     * @return list<array{id: int, ledger: Ledger, reported: ?array{at: string, source: string}, waiting: int, standing: ?array<string, mixed>, seen: int, history: list<array<string, mixed>>}>
     */
    public function ledgers(bool $standing = false, ?int $limit = null, int $offset = 0): array
    {
        if (!$this->installed()) {
            return [];
        }

        $rows = $this->db()->table(PeriodQueries::LEDGERS)->when($standing, static fn ($q) => $q->whereNotNull('answer_id'))
            ->orderBy('provider')->orderBy('entity')->orderBy('ledger')->orderBy('id')
            ->when($limit !== null, static fn ($q) => $q->offset($offset)->limit($limit))->get()->all();
        $ids = array_column($rows, 'id');
        $reports = $this->db()->table(PeriodQueries::REPORTS)->whereIn('id', array_filter(array_column($rows, 'report_id')))->get()->keyBy('id');
        $waiting = $this->db()->table(PeriodQueries::POSTINGS)->whereIn('ledger_id', $ids)->where('status', PostingRecord::WAITING)->where('review_code', PeriodRegistry::UNKNOWN)
            ->groupBy('ledger_id')->selectRaw('ledger_id, count(*) as n')->pluck('n', 'ledger_id');
        $acts = $this->db()->table(PeriodQueries::ANSWERS)->whereIn('ledger_id', $ids)->orderByDesc('id')->get()->groupBy('ledger_id');

        return array_map(static function (object $row) use ($reports, $waiting, $acts): array {
            $report = $row->report_id === null ? null : $reports[$row->report_id] ?? null;
            $history = array_map(self::act(...), ($acts[$row->id] ?? collect())->all());
            $stands = $row->answer_id === null ? [] : array_filter($history, static fn (array $act) => $act['id'] === (int) $row->answer_id);

            return ['id' => (int) $row->id, 'ledger' => PeriodQueries::ledgerOf($row),
                'reported' => $report === null ? null : ['at' => (string) $report->checked_at, 'source' => (string) $report->source],
                'waiting' => (int) ($waiting[$row->id] ?? 0), 'standing' => array_values($stands)[0] ?? null, 'seen' => $history[0]['id'] ?? 0,
                'history' => array_slice($history, 0, self::HISTORY_SHOWN)];
        }, $rows);
    }

    /** @return array{id: int, event: string, actor: string, reason: ?string, at: string, zone: ?string} */
    private static function act(object $row): array
    {
        return ['id' => (int) $row->id, 'event' => (string) $row->event, 'actor' => (string) $row->actor, 'reason' => (string) $row->reason,
            'at' => Timestamp::format(RowTimes::told($row, 'recorded_at', EventTime::zoneOf($row))), 'zone' => $row->day_zone];
    }

    private function record(DbConnection $db, int $ledgerId, string $event, ?int $answerId, string $actor, string $reason): int
    {
        $reason = trim(SecretMask::redact($reason, 500));

        if ($reason === '') {
            throw new \InvalidArgumentException('A standing answer is given and withdrawn with a reason.');
        }

        return (int) $db->table(PeriodQueries::ANSWERS)->insertGetId(['ledger_id' => $ledgerId, 'event' => $event, 'answer_id' => $answerId,
            'actor' => mb_substr($actor, 0, 191), 'reason' => $reason] + RowTimes::at(PeriodQueries::ANSWERS, 'recorded_at', Carbon::now(), true));
    }

    private function ledger(DbConnection $db, int $id): object
    {
        return $db->table(PeriodQueries::LEDGERS)->where('id', $id)->lockForUpdate()->first() ?? throw new PeriodException(PeriodException::UNKNOWN, "No ledger {$id}.");
    }

    /** An actor that is not known to be a person counts as none. */
    private function person(string $actor): void
    {
        if (DecisionEvidence::roleOf($actor) !== DecisionEvidence::OWNER) {
            throw new PeriodException(PeriodException::PEOPLE_ONLY, 'Only a person says that the periods of a ledger count as open, or takes that back.');
        }

        if (!$this->installed()) {
            throw new PeriodException(PeriodException::STATE, 'The table of these answers is missing: run the migrations.');
        }
    }

    private function db(): DbConnection
    {
        return DB::connection($this->connection);
    }
}
