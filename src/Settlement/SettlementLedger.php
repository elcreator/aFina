<?php

namespace Elcreator\aFina\Settlement;

use Carbon\Carbon;
use Elcreator\aFina\Events\Jcs;
use Elcreator\aFina\Review\ReviewException;
use Elcreator\aFina\Security\SecretMask;
use Illuminate\Database\Connection as DbConnection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Elcreator\aFina\Support\EventTime;
use Elcreator\aFina\Support\RowTimes;

/**
 * Records what SettlementImporter reads. Revisions and readings are only ever added to.
 *
 * The provider keeps its own balance, so its newest report is in effect at once; where it contradicts what was known, the
 * replaced revision stays in the history and a person is told. What a report leaves out erases nothing, except that a new
 * amount, fee or net does not go with the old ones. A movement a report does not have is never deleted.
 *
 * It publishes no event and writes no payment: a payout is money that was sold already.
 */
final class SettlementLedger
{
    /** Members of one sum: a new report that contradicts one of them replaces all. */
    private const MONEY = ['amount', 'fees', 'net', 'original', 'rate'];
    /** Goes with the sum too, but is calculated with nowhere: another number contradicts nothing. */
    private const NUMBER = 'conversion_number';
    private const EVIDENCE = [...self::MONEY, 'kind', 'balance', 'posted_at', 'payout', 'transfer', 'reverses'];

    /** A decision and a page being stored may block each other; the database then ends one of them. */
    private const ATTEMPTS = 3;

    /** Whether the columns of 2027_01_12_000001 are there; before that migration a reading neither resumes nor keeps a reason. */
    private ?bool $resumable = null;

    public function __construct(private SettlementReconciler $reconciler = new SettlementReconciler(), private ?string $connection = null)
    {
    }

    /**
     * Starts a reading of a period. Until it is finished the period counts as it did before.
     *
     * With $resume it carries on the newest reading of the period, when that one stopped before its last page: it takes
     * over the pages, movements, balances and time it had read, and position() tells where to go on. The stopped reading
     * stays as it was recorded.
     *
     * @internal for SettlementImporter
     */
    public function begin(SettlementRequest $request, bool $resume = false): int
    {
        return $this->db()->transaction(function (DbConnection $db) use ($request, $resume) {
            $period = $request->scope->toArray() + ['period_from' => $request->from, 'period_to' => $request->to];
            $zone = $db->getSchemaBuilder()->hasColumn(SettlementQueries::PERIODS, 'day_zone')
                ? EventTime::zone(SettlementRequest::dayZone($request->zone, $request->from),
                    $request->zone === null ? EventTime::ASSUMED : EventTime::RECORDED) : [];
            $db->table(SettlementQueries::PERIODS)->insertOrIgnore($period + $zone + ['uuid' => (string) Str::uuid(), 'created_at' => Carbon::now()]);
            // Should this reading be killed, the next one of the account checks the period.
            $db->table(SettlementQueries::PERIODS)->where($period)->update(['dirty' => true]);
            $periodId = $db->table(SettlementQueries::PERIODS)->where($period)->value('id');
            $stopped = $resume && $this->resumable() ? $db->table(SettlementQueries::IMPORTS)->where('period_id', $periodId)->orderByDesc('id')->lockForUpdate()->first() : null;

            // A complete reading, one that went round in circles, and one that stopped before its first page leave nothing to go on with.
            if ($stopped === null || $stopped->status === 'complete' || $stopped->resume_cursor === null) {
                return (int) $db->table(SettlementQueries::IMPORTS)->insertGetId(['period_id' => $periodId, 'status' => 'running', 'started_at' => Carbon::now()]);
            }

            // Only its complete pages are taken over: an incomplete one is read again and counted then.
            $state = self::state($stopped);
            $id = (int) $db->table(SettlementQueries::IMPORTS)->insertGetId(['period_id' => $periodId, 'status' => 'running', 'started_at' => Carbon::now(),
                'pages' => $state['pages'], 'as_of' => $state['as_of'], 'balances' => json_encode($state['balances'], JSON_THROW_ON_ERROR), 'resume_cursor' => $stopped->resume_cursor,
                'resume_state' => $stopped->resume_state, 'resumed_from' => (int) $stopped->id]);
            // Its sightings make the movements of the pages read before part of this reading, so a complete one lacks none of them.
            $db->table(SettlementQueries::SIGHTINGS)->insertUsing(['entry_id', 'import_id', 'as_of', 'page'], $db->table(SettlementQueries::SIGHTINGS)
                ->where('import_id', (int) $stopped->id)->where('page', '<=', $state['pages'])->select('entry_id')->selectRaw($id . ' as import_id')->addSelect('as_of', 'page'));

            return $id;
        });
    }

    /**
     * Where a reading goes on: the cursor of its next page, [] for the first one, the balances told so far, and the keys of
     * the cursors of its complete pages, as store() took them.
     *
     * @return array{cursor: array<string, mixed>, balances: list<array<string, int|string>>, read: list<string>}
     * @internal for SettlementImporter
     */
    public function position(int $importId): array
    {
        $import = $this->db()->table(SettlementQueries::IMPORTS)->where('id', $importId)->first() ?? throw new SettlementException("The settlement reading {$importId} is unknown.");

        return ['cursor' => SettlementQueries::decode($import->resume_cursor ?? null), 'balances' => array_values(SettlementQueries::decode($import->balances)),
            'read' => $this->resumable() ? self::state($import)['read'] : []];
    }

    /**
     * Records a page. The same page again changes nothing, and an incomplete one records none of its movements.
     *
     * @param array<string, mixed>|null $resumeAt the cursor to go on from should the reading stop now; null when nothing is left
     * @param list<array<string, int|string>>|null $balances all told so far, as for finish(); null keeps those recorded
     * @param string|null $cursor a key of the cursor the page was asked with, which position() lists once the page is complete
     * @internal for SettlementImporter
     */
    public function store(int $importId, SettlementPage $page, ?array $resumeAt = null, ?array $balances = null, ?string $cursor = null): void
    {
        $this->db()->transaction(function (DbConnection $db) use ($importId, $page, $resumeAt, $balances, $cursor) {
            [$import, $period] = $this->running($db, $importId);
            $scope = SettlementScope::ofRow($period)->toArray();
            // An incomplete page puts none of its movements in effect: they are recorded when it is read again complete.
            $entries = $page->complete ? $page->entries : [];
            $ids = array_values(array_unique(array_map(static fn (SettlementEntry $e) => $e->sourceId, $entries)));
            // One order for all, so that two readings wait for each other instead of blocking.
            sort($ids, SORT_STRING);
            $heads = $listed = [];

            foreach (array_chunk($ids, 200) as $chunk) {
                $now = Carbon::now();
                $db->table(SettlementQueries::ENTRIES)->insertOrIgnore(array_map(static fn (string $id) => $scope
                    + ['source_id' => $id, 'uuid' => (string) Str::uuid(), 'created_at' => $now, 'updated_at' => $now], $chunk));
                $rows = $db->table(SettlementQueries::ENTRIES)->where($scope)->whereIn('source_id', $chunk)->orderBy('source_id')->lockForUpdate()->get();
                $known = array_flip($db->table(SettlementQueries::SIGHTINGS)->where('import_id', $importId)->whereIn('entry_id', $rows->pluck('id')->all())->pluck('entry_id')->all());
                $new = [];

                foreach ($rows as $head) {
                    $heads[(string) $head->source_id] = $head;

                    if (!isset($known[$head->id])) {
                        $listed[(string) $head->source_id] = true;
                        $new[] = ['entry_id' => $head->id, 'import_id' => $importId, 'as_of' => $page->asOf] + ($this->resumable() ? ['page' => (int) $import->pages + 1] : []);
                    }
                }

                $db->table(SettlementQueries::SIGHTINGS)->insertOrIgnore($new);
            }

            $touched = [];

            foreach ($entries as $entry) {
                $head = $heads[$entry->sourceId];
                $before = [$head->posted_at, $head->payout_id, $head->transfer_id];

                $changed = $this->record($db, $head, $entry, $page->asOf, $importId);

                if ($changed) {
                    $touched[] = $before;
                }

                // Being listed by a reading can start or end a finding of the movement's own period, whatever period this reading is of.
                if ($changed || isset($listed[$entry->sourceId])) {
                    $touched[] = [$head->posted_at, $head->payout_id, $head->transfer_id];
                }
            }

            $this->markTouched($db, $scope, $touched);
            $asOf = $import->as_of === null || $page->asOf < $import->as_of ? $page->asOf : $import->as_of;
            $db->table(SettlementQueries::IMPORTS)->where('id', $importId)->update(['pages' => (int) $import->pages + 1, 'as_of' => $asOf]
                + (!$this->resumable() ? [] : ['resume_cursor' => $resumeAt === null ? null : json_encode($resumeAt, JSON_THROW_ON_ERROR)]
                    + (!$page->complete ? [] : ['resume_state' => json_encode(['pages' => (int) $import->pages + 1, 'as_of' => $asOf,
                        'balances' => $balances ?? array_values(SettlementQueries::decode($import->balances)),
                        'read' => [...self::state($import)['read'], ...($cursor === null ? [] : [$cursor])]], JSON_THROW_ON_ERROR)]))
                + ($balances === null ? [] : ['balances' => json_encode($balances, JSON_THROW_ON_ERROR)]));
        }, self::ATTEMPTS);
    }

    /**
     * Ends a reading, and checks every period of the account something changed in.
     *
     * @param string|null $problem why it is partial, null when every page was read
     * @param list<array<string, int|string>> $balances balance, currency, and opening and closing as far as told
     * @param string|null $reason one of SettlementPage::REASONS, what the source said of the page that was incomplete
     * @param string|null $note the source's note to it, masked already
     * @internal for SettlementImporter
     */
    public function finish(int $importId, ?string $problem, array $balances, ?string $reason = null, ?string $note = null): void
    {
        $scope = $this->db()->transaction(function (DbConnection $db) use ($importId, $problem, $balances, $reason, $note) {
            [$import, $period] = $this->running($db, $importId);

            if ($problem === null && ($import->as_of === null || $import->as_of < $period->period_to)) {
                $problem = SettlementImporter::NOT_FINAL;
            }

            $db->table(SettlementQueries::IMPORTS)->where('id', $importId)->update(['status' => $problem === null ? 'complete' : 'partial', 'problem' => $problem,
                'balances' => json_encode($balances, JSON_THROW_ON_ERROR), 'finished_at' => Carbon::now()]
                + (!$this->resumable() ? [] : ['reason' => in_array($reason, SettlementPage::REASONS, true) ? $reason : null,
                    'reason_note' => $reason === null || $note === null ? null : mb_substr($note, 0, 255)]));
            $scope = SettlementScope::ofRow($period)->toArray();
            // A reading may have proven that a movement of another period is still there, and the period after it begins with its closing balance.
            $db->table(SettlementQueries::PERIODS)->where($scope)->where('period_from', '<=', $period->period_to)->where('period_to', '>', $period->period_from)->update(['dirty' => true]);

            return $scope;
        });

        $this->checkDirty($scope);
    }

    /** @param array<string, string> $scope */
    private function checkDirty(array $scope): void
    {
        foreach ($this->db()->table(SettlementQueries::PERIODS)->where($scope)->where('dirty', true)->orderBy('period_from')->orderBy('id')->pluck('id') as $id) {
            $this->db()->transaction(fn (DbConnection $db) => $this->check($db, (int) $id), self::ATTEMPTS);
        }
    }

    /**
     * Carries out an operator's decision on an open review. It changes no amount: a difference stays one, and is decided.
     *
     * @param string $action one of SettlementReviews' actions for the review's findings
     * @throws ReviewException the review is not open any more, or the decision does not fit it
     * @internal for SettlementReviews, behind the admin layer's permission check
     */
    public function decide(int $reviewId, string $action, string $actor, string $reason): void
    {
        $scope = null;
        $open = $this->db()->transaction(function (DbConnection $db) use ($reviewId, $action, $actor, $reason, &$scope): bool {
            $periodId = $db->table(SettlementQueries::REVIEWS)->where('id', $reviewId)->value('period_id');
            // What changed since the review was shown replaces it first.
            $period = $periodId === null ? null : $this->check($db, (int) $periodId);
            $review = $db->table(SettlementQueries::REVIEWS)->where('id', $reviewId)->whereNull('closed_at')->lockForUpdate()->first();

            if ($period === null || $review === null) {
                return false;
            }

            if (!in_array($action, SettlementReviews::actionsOf(array_keys(SettlementQueries::decode($review->findings))), true)) {
                throw new ReviewException('This decision does not fit the review.');
            }

            $reason = trim(SecretMask::redact($reason, 500));
            $who = ['actor' => mb_substr($actor, 0, 191), 'reason' => $reason === '' ? null : $reason];

            if ($action === SettlementReviews::WITHDRAWN) {
                $this->withdraw($db, $period, (string) $review->balance, (string) $review->currency, $who);
            }

            $db->table(SettlementQueries::REVIEWS)->where('id', $review->id)->update(['closed_at' => Carbon::now(), 'action' => $action] + $who);
            $this->check($db, (int) $period->id);
            $scope = SettlementScope::ofRow($period)->toArray();

            return true;
        }, self::ATTEMPTS);

        if (!$open) {
            throw new ReviewException("Settlement review {$reviewId} is unknown, closed or replaced by a newer one.");
        }

        // A withdrawal may change the payouts and transfers of other periods.
        $this->checkDirty($scope);
    }

    /**
     * Records one report of a movement and updates $head. Returns whether what is in effect changed.
     */
    private function record(DbConnection $db, object $head, SettlementEntry $entry, string $asOf, int $importId): bool
    {
        $content = $entry->content();

        if ($head->current_revision === null) {
            $this->append($db, $head, $content, SettlementRecord::REPORTED, $asOf, $importId);

            return true;
        }

        $current = $db->table(SettlementQueries::REVISIONS)->where('entry_id', $head->id)->where('revision', $head->current_revision)->first();
        $known = SettlementQueries::decode($current->data);
        [$merged, $corrected] = $this->merge($known, $content);
        $same = Jcs::hash($merged) === $current->data_hash && !$head->withdrawn;

        if ($asOf < $head->seen_as_of) {
            $hash = Jcs::hash($content);

            if (!$same && !$db->table(SettlementQueries::REVISIONS)->where('entry_id', $head->id)->where('data_hash', $hash)->exists()) {
                $this->append($db, $head, $content, SettlementRecord::LATE, $asOf, $importId);
            }

            return false;
        }

        if (!$same) {
            $this->append($db, $head, $merged, $corrected || $head->withdrawn ? SettlementRecord::CORRECTED : SettlementRecord::REPORTED, $asOf, $importId);

            return true;
        }

        if ($asOf > $head->seen_as_of) {
            $db->table(SettlementQueries::ENTRIES)->where('id', $head->id)->update(['seen_as_of' => $asOf]);
            $head->seen_as_of = $asOf;
        }

        return false;
    }

    /**
     * @param array<string, mixed> $known
     * @param array<string, mixed> $new
     * @return array{0: array<string, mixed>, 1: bool} what is known now, and whether the new report contradicts what was
     */
    private function merge(array $known, array $new): array
    {
        // A report that cannot classify a movement says OTHER: that is no evidence against the kind known before.
        if ($new['kind'] === SettlementEntry::OTHER && $known['kind'] !== SettlementEntry::OTHER) {
            $kept = $this->mergeContent($known, ['kind' => $known['kind']] + $new);

            try {
                SettlementEntry::fromContent('x', $kept[0]);

                return $kept;
            } catch (\InvalidArgumentException) {
                // The known kind does not fit what is reported now (a sign): the report is a correction.
            }
        }

        return $this->mergeContent($known, $new);
    }

    /**
     * @param array<string, mixed> $known
     * @param array<string, mixed> $new
     * @return array{0: array<string, mixed>, 1: bool}
     */
    private function mergeContent(array $known, array $new): array
    {
        $contradicted = [];

        foreach (self::EVIDENCE as $key) {
            // A first payout, and the kind of a movement the connector did not know before, are news and no contradiction.
            if (isset($known[$key], $new[$key]) && Jcs::encode($known[$key]) !== Jcs::encode($new[$key])
                && !($key === 'payout' && $known[$key] === '') && !($key === 'kind' && $known[$key] === SettlementEntry::OTHER)) {
                $contradicted[] = $key;
            }
        }

        $base = array_intersect($contradicted, self::MONEY) === [] ? $known : array_diff_key($known, array_flip([...self::MONEY, self::NUMBER]));

        if ($new['kind'] !== $known['kind']) {
            unset($base['itemized']);
        }

        $merged = $new + $base;

        if (isset($known['references'], $new['references'])) {
            $merged['references'] = $new['references'] + $known['references'];
        }

        // The same number again without its unit does not make the unit unknown.
        if (isset($base[self::NUMBER], $new[self::NUMBER]) && $base[self::NUMBER]['number'] === $new[self::NUMBER]['number']) {
            $merged[self::NUMBER] = $new[self::NUMBER] + $base[self::NUMBER];
        }

        return [$merged, $contradicted !== []];
    }

    /**
     * @param array<string, mixed> $data
     * @param array{actor?: string, reason?: string|null} $who
     */
    private function append(DbConnection $db, object $head, array $data, string $origin, string $asOf, ?int $importId, array $who = []): void
    {
        $revision = 1 + (int) $db->table(SettlementQueries::REVISIONS)->where('entry_id', $head->id)->max('revision');
        $db->table(SettlementQueries::REVISIONS)->insert($who + ['entry_id' => $head->id, 'revision' => $revision, 'origin' => $origin, 'data' => Jcs::encode($data),
            'data_hash' => Jcs::hash($data), 'as_of' => $asOf, 'import_id' => $importId, 'created_at' => Carbon::now()]);

        if ($origin === SettlementRecord::LATE) {
            return;
        }

        $entry = SettlementEntry::fromContent((string) $head->source_id, $data);
        $update = ['current_revision' => $revision, 'kind' => $entry->kind, 'balance' => $entry->balance, 'currency' => $entry->amount->currency, 'posted_at' => $entry->postedAt,
            'amount_minor' => $entry->amount->amount_minor, 'fee_minor' => $entry->feeTotal()?->amount_minor, 'net_minor' => $entry->movement()?->amount_minor,
            'gap_minor' => $entry->netGap()?->amount_minor, 'payout_id' => $data['payout'] ?? null, 'itemized' => $entry->itemized, 'transfer_id' => $entry->transfer,
            'reverses' => $entry->reverses, 'withdrawn' => $origin === SettlementRecord::WITHDRAWN, 'seen_as_of' => $asOf, 'updated_at' => Carbon::now()]
            + ($origin === SettlementRecord::CORRECTED ? ['corrected_revision' => $revision] : []);
        $db->table(SettlementQueries::ENTRIES)->where('id', $head->id)->update($update);

        foreach ($update as $column => $value) {
            $head->{$column} = $value;
        }
    }

    /** @param array{actor: string, reason: string|null} $who */
    private function withdraw(DbConnection $db, object $period, string $balance, string $currency, array $who): void
    {
        $touched = [];

        foreach ($this->reconciler->notListed($db, $period, $balance, $currency)->orderBy('source_id')->lockForUpdate()->get() as $head) {
            $data = SettlementQueries::decode($db->table(SettlementQueries::REVISIONS)->where('entry_id', $head->id)->where('revision', $head->current_revision)->value('data'));
            $this->append($db, $head, $data, SettlementRecord::WITHDRAWN, (string) $head->seen_as_of, null, $who);
            $touched[] = [$head->posted_at, $head->payout_id, $head->transfer_id];
        }

        $this->markTouched($db, SettlementScope::ofRow($period)->toArray(), $touched);
    }

    /**
     * Marks the periods to check again: those of the changed movements, of their payouts and of the other side of their transfers.
     *
     * @param array<string, string> $scope
     * @param list<array{0: string|null, 1: string|null, 2: string|null}> $touched posted at, payout, transfer
     */
    private function markTouched(DbConnection $db, array $scope, array $touched): void
    {
        $column = static fn (int $i): array => array_values(array_unique(array_filter(array_column($touched, $i), static fn (?string $v) => $v !== null && $v !== '')));
        $times = $column(0);

        foreach ([['payout_id', $column(1)], ['transfer_id', $column(2)]] as [$name, $ids]) {
            foreach (array_chunk($ids, 500) as $chunk) {
                $times = [...$times, ...$db->table(SettlementQueries::ENTRIES)->where($scope)->whereIn($name, $chunk)
                    ->when($name === 'payout_id', static fn ($q) => $q->where('kind', SettlementEntry::PAYOUT))->whereNotNull('posted_at')->pluck('posted_at')->all()];
            }
        }

        if ($times !== []) {
            $db->table(SettlementQueries::PERIODS)->where($scope)->where('period_from', '<=', max($times))->where('period_to', '>', min($times))->update(['dirty' => true]);
        }
    }

    /**
     * Opens, replaces and closes the reviews of a period. The lock comes before the first plain read, so that on MySQL
     * the snapshot holds whatever was recorded before; what is recorded later marks the period anew.
     */
    private function check(DbConnection $db, int $periodId): object
    {
        $period = $db->table(SettlementQueries::PERIODS)->where('id', $periodId)->lockForUpdate()->first() ?? throw new SettlementException('The period is not recorded.');
        [$whole, $lines] = $this->reconciler->reconcile($db, $period);
        $wanted = [' ' => $whole];

        foreach ($lines as $line) {
            $wanted["{$line['line']->balance} {$line['line']->currency}"] = $line['findings'];
        }

        $reviews = $db->table(SettlementQueries::REVIEWS)->where('period_id', $periodId)->orderBy('id')->get()->groupBy(static fn (object $r) => "{$r->balance} {$r->currency}");

        foreach ($wanted + array_map(static fn () => [], $reviews->all()) as $key => $findings) {
            $this->review($db, $periodId, (string) $key, $findings, $reviews[$key] ?? collect());
        }

        $db->table(SettlementQueries::PERIODS)->where('id', $periodId)->update(['dirty' => false]);

        return $period;
    }

    /**
     * @param array<string, array{numbers: array<string, string>, hash: string}> $findings
     * @param \Illuminate\Support\Collection<int, object> $reviews all of this balance, oldest first
     */
    private function review(DbConnection $db, int $periodId, string $key, array $findings, \Illuminate\Support\Collection $reviews): void
    {
        foreach ($reviews as $review) {
            foreach ($review->action === null ? [] : SettlementQueries::decode($review->findings) as $code => $finding) {
                // A decision holds as long as the numbers do.
                if (($findings[$code]['hash'] ?? null) === $finding['hash'] && SettlementReviews::covers((string) $review->action, (string) $code)) {
                    unset($findings[$code]);
                }
            }
        }

        $hash = Jcs::hash(array_map(static fn (array $f) => $f['hash'], $findings));
        $open = $reviews->whereNull('closed_at')->first();

        if ($open !== null && $findings !== [] && $open->findings_hash === $hash) {
            // The movements a finding names are no part of its hash, and a review opened before they were named has none.
            $stored = SettlementQueries::decode($open->findings);
            $named = $stored;

            foreach ($findings as $code => $finding) {
                if (isset($finding['movements'])) {
                    $named[$code]['movements'] = $finding['movements'];
                }
            }

            if ($named !== $stored) {
                $db->table(SettlementQueries::REVIEWS)->where('id', $open->id)->update(['findings' => json_encode($named, JSON_THROW_ON_ERROR)]);
            }

            return;
        }

        if ($open !== null) {
            $db->table(SettlementQueries::REVIEWS)->where('id', $open->id)->whereNull('closed_at')->update(['closed_at' => Carbon::now()]);
        }

        if ($findings !== []) {
            [$balance, $currency] = explode(' ', $key);
            $db->table(SettlementQueries::REVIEWS)->insert(['period_id' => $periodId, 'balance' => $balance, 'currency' => $currency, 'code' => array_key_first($findings),
                'findings' => json_encode($findings, JSON_THROW_ON_ERROR), 'findings_hash' => $hash] + RowTimes::at(SettlementQueries::REVIEWS, 'opened_at', Carbon::now()));
        }
    }

    /** @return array{0: object, 1: object} the running import and its period */
    private function running(DbConnection $db, int $importId): array
    {
        $import = $db->table(SettlementQueries::IMPORTS)->where('id', $importId)->where('status', 'running')->lockForUpdate()->first();

        if ($import === null) {
            throw new SettlementException("The settlement reading {$importId} is not running.");
        }

        return [$import, $db->table(SettlementQueries::PERIODS)->where('id', $import->period_id)->first()];
    }

    private function resumable(): bool
    {
        return $this->resumable ??= $this->db()->getSchemaBuilder()->hasColumn(SettlementQueries::IMPORTS, 'resume_state');
    }

    /**
     * What a reading had after its last complete page.
     *
     * @return array{pages: int, as_of: string|null, balances: list<array<string, int|string>>, read: list<string>}
     */
    private static function state(object $import): array
    {
        $state = SettlementQueries::decode($import->resume_state ?? null);

        return ['pages' => (int) ($state['pages'] ?? 0), 'as_of' => $state['as_of'] ?? null, 'balances' => $state['balances'] ?? [], 'read' => $state['read'] ?? []];
    }

    private function db(): DbConnection
    {
        return DB::connection($this->connection);
    }
}
