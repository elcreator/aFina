<?php

namespace Elcreator\aFina\Fx;

use Carbon\Carbon;
use Elcreator\aFina\Delivery\Parking;
use Elcreator\aFina\Delivery\Subject;
use Elcreator\aFina\Events\Jcs;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Review\ReviewException;
use Elcreator\aFina\Security\SecretMask;
use Illuminate\Database\Connection as DbConnection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Where packages record how an accounting event was valued in another currency. Each call is one transaction on the
 * kernel connection, joining the caller's when one is open; in a transaction that also publishes, publish first
 * (see Parking::wakeKey()).
 *
 * Nothing is overwritten. The same report again changes nothing; a report that adds what was unknown is a new
 * revision; one that contradicts a known amount or rate waits as a proposal, and the recorded one stays in effect,
 * until an operator decides. What a report leaves out never erases what is known, an operator's rate included.
 *
 * Locks go from the settled or corrected entry to the entry itself, so parts of one document are counted in turn.
 * Reads under them are locking reads: on MySQL an older snapshot would miss a part committed meanwhile.
 */
final class FxRegistry
{
    /** Members that contradict the recorded revision when both know them and they differ. */
    private const EVIDENCE = ['original', 'currency', 'value', 'rate', 'applied', 'direction', 'fees', 'rounding', 'net'];

    private const MAX_DEPTH = 10;

    private FxQueries $queries;

    public function __construct(private FxFindings $findings = new FxFindings(), ?FxQueries $queries = null, private ?string $connection = null)
    {
        $this->queries = $queries ?? new FxQueries($connection);
    }

    /** @param array<string, mixed> $settings the `fx` config section */
    public static function fromSettings(array $settings, ?FxQueries $queries = null): self
    {
        return new self(new FxFindings(max(0, (int) ($settings['tolerance_minor'] ?? 1)), max(0, (int) ($settings['max_drift_percent'] ?? 15))), $queries);
    }

    /**
     * Records an entry, or what is new about one already recorded under the same provider, connection, environment,
     * purpose and event key. Check ready() of the answer before you rely on it.
     *
     * @throws FxException INVERTED when the amounts match the inverse of the rate; CURRENCY, UNKNOWN or CONFLICT for a wrong link
     */
    public function record(FxEntry $entry): FxRecord
    {
        if ($entry->value !== null && $entry->rate !== null && $this->findings->inverted($entry->original, $entry->value, $entry->rate, $entry->rounding)) {
            throw new FxException(FxException::INVERTED, 'The value ' . FxFindings::text($entry->value) . ' of ' . FxFindings::text($entry->original)
                . " fits the inverse of {$entry->rate->text()}, not the rate: base and quote are the wrong way round.");
        }

        return $this->db()->transaction(function (DbConnection $db) use ($entry) {
            $identity = ['provider' => $entry->provider, 'connection_id' => $entry->connectionId, 'environment' => $entry->environment,
                'purpose' => $entry->purpose, 'event_key' => $entry->eventKey];
            $known = $db->table(FxQueries::ENTRIES)->where($identity)->first();
            $target = $this->lockTarget($db, $entry, $known);

            if ($known === null) {
                // insertOrIgnore: a concurrent first report does not abort the caller's transaction on PostgreSQL.
                $db->table(FxQueries::ENTRIES)->insertOrIgnore($identity + ['uuid' => (string) Str::uuid(), 'created_at' => Carbon::now(), 'updated_at' => Carbon::now()]);
            }

            $head = $db->table(FxQueries::ENTRIES)->where($identity)->lockForUpdate()->first();
            $id = (int) $head->id;
            $before = $head->current_revision === null ? null : $this->queries->current($db, $head, true);
            $linked = $this->link($db, $head, $before, $entry, $target);
            $changed = $this->append($db, $this->head($db, $id), $entry, $target);
            $touched = $linked || $changed ? $this->settle($db, $id, $target === null ? null : (int) $target->id) : [];
            $record = $this->queries->current($db, $this->head($db, $id), true);
            $woken = array_diff($touched, [$id]);

            if ($before?->ready() !== true && $record->ready()) {
                $woken[] = $id;
            }

            $this->wake($db, $woken);

            return $record;
        });
    }

    /**
     * Carries out an operator's decision on an open review. The replaced revision and the decision stay recorded.
     *
     * @param string $action one of FxReviews' actions for the review's code
     * @param ExchangeRate|null $rate the approved rate, for FxReviews::APPROVE_RATE
     * @throws ReviewException the review is not open any more, or the decision does not fit it
     * @internal for FxReviews, behind the admin layer's permission check
     */
    public function decide(int $reviewId, string $action, string $actor, string $reason, ?ExchangeRate $rate = null): void
    {
        $this->db()->transaction(function (DbConnection $db) use ($reviewId, $action, $actor, $reason, $rate) {
            $entryId = $db->table(FxQueries::REVIEWS)->where('id', $reviewId)->value('entry_id');
            $known = $entryId === null ? null : $db->table(FxQueries::ENTRIES)->where('id', $entryId)->first();
            $targetId = $known->settles_id ?? $known->corrects_id ?? null;

            if ($targetId !== null) {
                $this->head($db, (int) $targetId);
            }

            $head = $known === null ? null : $this->head($db, (int) $known->id);
            $review = $db->table(FxQueries::REVIEWS)->where('id', $reviewId)->whereNull('closed_at')->lockForUpdate()->first();

            if ($head === null || $review === null) {
                throw new ReviewException("Exchange-rate review {$reviewId} is unknown, closed or replaced by a newer one.");
            }

            if (!in_array($action, FxReviews::actionsOf((string) $review->code), true)) {
                throw new ReviewException('This decision does not fit the review.');
            }

            $reason = trim(SecretMask::redact($reason, 500));
            $who = ['actor' => mb_substr($actor, 0, 191), 'reason' => $reason === '' ? null : $reason];

            match ($action) {
                FxReviews::APPROVE_RATE => $this->approve($db, $head, $rate ?? throw new ReviewException('An approved rate is needed.'), $who),
                FxReviews::ACCEPT_CHANGE => $this->promote($db, $head, (int) $review->revision, $who),
                FxReviews::KEEP_RECORDED => $this->reject($db, $head, (int) $review->revision, $who),
                default => null, // explain and external: the closed review is the record
            };

            $db->table(FxQueries::REVIEWS)->where('id', $review->id)->update(['closed_at' => Carbon::now(), 'action' => $action] + $who);
            $this->wake($db, $this->settle($db, (int) $head->id, $targetId === null ? null : (int) $targetId));
        });
    }

    /** Locks what the entry settles or corrects, as given or as recorded earlier. */
    private function lockTarget(DbConnection $db, FxEntry $entry, ?object $known): ?object
    {
        $uuid = $entry->settles ?? $entry->corrects;

        if ($uuid === null) {
            $id = $known->settles_id ?? $known->corrects_id ?? null;

            return $id === null ? null : $this->head($db, (int) $id);
        }

        $target = $db->table(FxQueries::ENTRIES)->where('uuid', $uuid)->whereNotNull('current_revision')->lockForUpdate()->first()
            ?? throw new FxException(FxException::UNKNOWN, "No exchange-rate entry {$uuid}.");

        if ($target->environment !== $entry->environment || $target->purpose === FxEntry::TAX) {
            throw new FxException(FxException::CONFLICT, 'The linked entry is of another environment or a tax value.');
        }

        return $target;
    }

    /** Links are only added, never changed. Returns whether the target is new. */
    private function link(DbConnection $db, object $head, ?FxRecord $current, FxEntry $entry, ?object $target): bool
    {
        $update = [];
        $linked = false;

        if ($target !== null) {
            $column = $entry->purpose === FxEntry::CORRECTION ? 'corrects_id' : 'settles_id';
            $content = $this->queries->current($db, $target, true);
            $counted = $entry->applied ?? $current->applied ?? $entry->original;

            if ($content->currency !== $entry->currency) {
                throw new FxException(FxException::CURRENCY, "The linked entry is valued in {$content->currency}, this one in {$entry->currency}.");
            }

            self::assertCovers($counted, $content);

            if ($head->{$column} === null) {
                $this->assertNoCycle($db, $head, $target);
                $update[$column] = $target->id;
                $linked = true;

                if ($column === 'settles_id') {
                    $update['settles_seq'] = 1 + (int) $db->table(FxQueries::ENTRIES)->where('settles_id', $target->id)->sharedLock()->pluck('settles_seq')->max();
                }
            } elseif ((int) $head->{$column} !== (int) $target->id) {
                throw new FxException(FxException::CONFLICT, 'The entry is already linked to another one.');
            }
        }

        foreach (['document_id' => $entry->documentId, 'payment_id' => $entry->paymentId] as $column => $value) {
            if ($value === null || $head->{$column} === $value) {
                continue;
            }

            if ($head->{$column} !== null) {
                throw new FxException(FxException::CONFLICT, "The entry already has another {$column}.");
            }

            if ($column === 'document_id' && !$db->table('afina_documents')->where('uuid', $value)->exists()) {
                throw new FxException(FxException::UNKNOWN, "No document {$value}.");
            }

            $update[$column] = $value;
        }

        $orders = $head->orders === null ? [] : json_decode((string) $head->orders, true, 8, JSON_THROW_ON_ERROR);
        $all = $orders;

        foreach ($entry->orders as $order) {
            if (!in_array($order->toArray(), $all, true)) {
                $all[] = $order->toArray();
            }
        }

        if ($all !== $orders) {
            $update['orders'] = self::json($all);
        }

        if ($update !== []) {
            $db->table(FxQueries::ENTRIES)->where('id', $head->id)->update($update + ['updated_at' => Carbon::now()]);
        }

        return $linked;
    }

    private static function assertCovers(Money $counted, FxRecord $target): void
    {
        if ($counted->currency !== $target->original->currency) {
            throw new FxException(FxException::CURRENCY, "The linked entry is in {$target->original->currency}: say with `applied` how much of it this one covers.");
        }
    }

    private function assertNoCycle(DbConnection $db, object $head, object $target): void
    {
        for ($up = $target, $i = 0; $up !== null; $i++) {
            if ((int) $up->id === (int) $head->id || $i >= self::MAX_DEPTH) {
                throw new FxException(FxException::CONFLICT, 'Exchange-rate entries cannot settle each other in a circle.');
            }

            $next = $up->settles_id ?? $up->corrects_id;
            $up = $next === null ? null : $db->table(FxQueries::ENTRIES)->where('id', $next)->first();
        }
    }

    /** Adds a revision for a report that says something new. Returns whether the entry changed. */
    private function append(DbConnection $db, object $head, FxEntry $entry, ?object $target): bool
    {
        $revisions = $db->table(FxQueries::REVISIONS)->where('entry_id', $head->id)->orderBy('revision')->lockForUpdate()->get();
        // Late reports are kept too, so the newest one is not always the last.
        $reports = $revisions->whereNotNull('reported_hash');
        $latest = $reports->where('late', 0)->last();
        $hash = $entry->contentHash();
        $timed = $latest !== null && $entry->asOf !== null && $latest->as_of !== null;

        if ($latest !== null && $latest->reported_hash === $hash) {
            if ($entry->asOf !== null && ($latest->as_of === null || $entry->asOf > $latest->as_of)) {
                $db->table(FxQueries::REVISIONS)->where('id', $latest->id)->update(['as_of' => $entry->asOf]);
            }

            return false;
        }

        // Said before, and no time proves that it was said again: a retry that comes late.
        if ($reports->contains('reported_hash', $hash) && !($timed && $entry->asOf > $latest->as_of)) {
            return false;
        }

        $late = $timed && $entry->asOf < $latest->as_of;
        $row = ['origin' => FxRecord::REPORTED, 'reported' => self::json($entry->content()), 'reported_hash' => $hash, 'as_of' => $entry->asOf, 'late' => $late];
        $current = $head->current_revision === null ? null : self::data($revisions->firstWhere('revision', (int) $head->current_revision));
        $open = $revisions->firstWhere('status', FxRecord::PROPOSED);
        $open = $open === null || $late ? null : self::data($open);
        // A report that only adds to an open proposal says nothing against it: the proposal goes on with the addition.
        $report = $open === null || self::contradicts($open, $entry->content()) ? $entry->content() : $this->complete($entry->content(), $open);
        $data = $this->complete($report, $current);

        // No report can lift the requirement: one that leaves it out looks the same.
        if ($reports->contains(static fn (object $r) => (json_decode((string) $r->reported, true, 16, JSON_THROW_ON_ERROR)['rate_required'] ?? false) === true)) {
            $data['rate_required'] = true;
        }

        if ($late) {
            $this->insert($db, $head, $data, $row + ['status' => FxRecord::SUPERSEDED]);

            // History only, but for the requirement: it holds whenever it was said.
            return $entry->rateRequired && $this->requireRate($db, $head);
        }

        if ($target !== null) {
            // Again, now for a changed original whose covered part was never told.
            self::assertCovers(Money::fromArray($data['applied'] ?? $data['original']), $this->queries->current($db, $target, true));
        }

        if ($entry->purpose === FxEntry::CORRECTION && $target !== null) {
            $data = $this->inherit($data, $this->queries->current($db, $target, true));
        }

        $proposed = $current !== null && self::contradicts($current, $data);
        $db->table(FxQueries::REVISIONS)->where('entry_id', $head->id)
            ->whereIn('status', $proposed ? [FxRecord::PROPOSED] : [FxRecord::PROPOSED, FxRecord::CURRENT])->update(['status' => FxRecord::SUPERSEDED]);
        $revision = $this->insert($db, $head, $data, $row + ['status' => $proposed ? FxRecord::PROPOSED : FxRecord::CURRENT]);

        if (!$proposed) {
            $this->point($db, $head, $revision);
        }

        return true;
    }

    /**
     * The report with what it does not say taken from the revision in effect, as long as that still holds.
     *
     * @param array<string, mixed> $report
     * @param array<string, mixed>|null $current
     * @return array<string, mixed>
     */
    private function complete(array $report, ?array $current): array
    {
        if (isset($report['rate'])) {
            $report['rate_origin'] ??= FxRecord::REPORTED;
        }

        if ($current === null) {
            return $report;
        }

        // These hold whatever the amounts become.
        $keep = ['date', 'difference_by'];

        if ($current['original'] !== $report['original'] || $current['currency'] !== $report['currency']) {
            // All of the old amount is all of the new one; a part, or an amount in another currency, stays what it was.
            if (($current['applied'] ?? null) !== $current['original']) {
                $keep[] = 'applied';
            }

            return $report + array_intersect_key($current, array_flip($keep));
        }

        $newRate = isset($report['rate'], $current['rate']) && !self::same('rate', $report['rate'], $current['rate']);
        $newValue = isset($report['value'], $current['value']) && $report['value'] !== $current['value'];
        array_push($keep, 'applied', 'fees');

        // A new rate makes the old value doubtful and the other way round; what was derived from them goes too.
        if (!$newRate) {
            $keep[] = 'value';
        }

        if (!$newValue && !isset($report['rate'])) {
            array_push($keep, 'rate', 'rate_origin');
        }

        if (!$newRate && !$newValue) {
            array_push($keep, 'rounding', 'net', 'difference');
        }

        return $report + array_intersect_key($current, array_flip($keep));
    }

    /**
     * A correction without a rate or value of its own takes those of the entry it corrects, as they are now.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function inherit(array $data, FxRecord $corrected): array
    {
        $original = Money::fromArray($data['original']);

        if (isset($data['rate']) || isset($data['value']) || $original->currency === $data['currency']) {
            return $data;
        }

        if ($corrected->rate !== null) {
            return ['rate' => $corrected->rate->toArray(), 'rate_origin' => FxRecord::CORRECTED] + $data;
        }

        $share = FxFindings::share($original, $corrected);

        return $share === null ? $data : ['value' => $share->toArray()] + $data;
    }

    /**
     * @param array<string, mixed> $current
     * @param array<string, mixed> $data
     */
    private static function contradicts(array $current, array $data): bool
    {
        foreach (self::EVIDENCE as $member) {
            if (isset($current[$member], $data[$member]) && !self::same($member, $current[$member], $data[$member])) {
                return true;
            }
        }

        return false;
    }

    private static function same(string $member, mixed $a, mixed $b): bool
    {
        return $member === 'rate' ? ExchangeRate::fromArray($a)->sameRate(ExchangeRate::fromArray($b)) : $a === $b;
    }

    /** @param array{actor: string, reason: ?string} $who */
    private function approve(DbConnection $db, object $head, ExchangeRate $rate, array $who): void
    {
        $record = $this->queries->current($db, $head, true);

        if (!$rate->converts($record->original->currency, $record->currency)) {
            throw new ReviewException("The rate must be between {$record->original->currency} and {$record->currency}.");
        }

        if ($record->value !== null && $this->findings->inverted($record->original, $record->value, $rate, $record->rounding)) {
            throw new ReviewException("The recorded value fits the inverse of {$rate->text()}; check which currency the rate is for one unit of.");
        }

        $row = $this->currentRow($db, $head);
        $data = ['rate' => $rate->toArray(), 'rate_origin' => FxRecord::OPERATOR] + self::data($row);
        $this->replace($db, $head, $row, $data, ['origin' => FxRecord::OPERATOR] + $who);
    }

    /** @param array{actor: string, reason: ?string} $who */
    private function promote(DbConnection $db, object $head, int $revision, array $who): void
    {
        $required = self::data($this->currentRow($db, $head))['rate_required'] ?? false;
        $db->table(FxQueries::REVISIONS)->where('entry_id', $head->id)->where('status', FxRecord::CURRENT)->update(['status' => FxRecord::SUPERSEDED]);
        $db->table(FxQueries::REVISIONS)->where('entry_id', $head->id)->where('revision', $revision)->update(['status' => FxRecord::CURRENT] + $who);
        $this->point($db, $head, $revision);

        // A late report may have asked for the rate while the proposal waited.
        if ($required) {
            $this->requireRate($db, $this->head($db, (int) $head->id));
        }
    }

    /** @param array{actor: string, reason: ?string} $who */
    private function reject(DbConnection $db, object $head, int $revision, array $who): void
    {
        $refused = $db->table(FxQueries::REVISIONS)->where('entry_id', $head->id)->where('revision', $revision)->lockForUpdate()->first();
        $db->table(FxQueries::REVISIONS)->where('id', $refused->id)->update(['status' => FxRecord::REJECTED] + $who);

        // The numbers are refused, the requirement is not one of them.
        if ((self::data($refused)['rate_required'] ?? false) === true) {
            $this->requireRate($db, $head);
        }
    }

    /** Adds the requirement to the revision in effect, the rest stays as it is. Returns whether it was new. */
    private function requireRate(DbConnection $db, object $head): bool
    {
        $row = $this->currentRow($db, $head);
        $data = self::data($row);

        if (($data['rate_required'] ?? false) === true) {
            return false;
        }

        $this->replace($db, $head, $row, ['rate_required' => true] + $data, ['origin' => $row->origin, 'actor' => $row->actor, 'reason' => $row->reason]);

        return true;
    }

    /** A correction that waited for the rate of what it corrects gets it. */
    private function follow(DbConnection $db, object $head): void
    {
        $row = $this->currentRow($db, $head);
        $before = self::data($row);
        $data = $this->inherit($before, $this->queries->current($db, $this->head($db, (int) $head->corrects_id), true));

        if ($data !== $before) {
            $this->replace($db, $head, $row, $data, ['origin' => FxRecord::CORRECTED]);
        }
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $columns
     */
    private function replace(DbConnection $db, object $head, object $row, array $data, array $columns): void
    {
        $db->table(FxQueries::REVISIONS)->where('id', $row->id)->update(['status' => FxRecord::SUPERSEDED]);
        $this->point($db, $head, $this->insert($db, $head, $data, ['status' => FxRecord::CURRENT] + $columns));
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $columns
     */
    private function insert(DbConnection $db, object $head, array $data, array $columns): int
    {
        $revision = 1 + (int) $db->table(FxQueries::REVISIONS)->where('entry_id', $head->id)->orderByDesc('revision')->lockForUpdate()->value('revision');
        $db->table(FxQueries::REVISIONS)->insert($columns + ['entry_id' => $head->id, 'revision' => $revision, 'data' => self::json($data), 'created_at' => Carbon::now()]);

        return $revision;
    }

    private function point(DbConnection $db, object $head, int $revision): void
    {
        $db->table(FxQueries::ENTRIES)->where('id', $head->id)->update(['current_revision' => $revision, 'updated_at' => Carbon::now()]);
    }

    /**
     * After a change: the settled amount, the review of the entry and those of everything valued against it.
     *
     * @return list<int> the entries looked at
     */
    private function settle(DbConnection $db, int $id, ?int $targetId, int $depth = 0): array
    {
        $head = $this->head($db, $id);
        $record = $head->settles_id === null ? null : $this->queries->current($db, $head, true);
        // Not in the currency of the target any more: such minor units must not be added to those of other parts.
        $applied = $record === null || $record->applied->currency !== $this->queries->current($db, $this->head($db, (int) $head->settles_id), true)->original->currency
            ? null : $record->applied->amount_minor * ($record->direction === FxEntry::OUT ? -1 : 1);
        $moved = ($head->applied_minor === null ? null : (int) $head->applied_minor) !== $applied;
        $db->table(FxQueries::ENTRIES)->where('id', $id)->update(['applied_minor' => $applied]);
        $this->review($db, $this->head($db, $id));
        $touched = [$id];

        // Later parts of the same entry start where this one ends, and an earlier refund may have waited for this payment.
        if ($moved && $targetId !== null) {
            $others = $db->table(FxQueries::ENTRIES)->where('settles_id', $targetId)->where('id', '!=', $id);

            foreach ($others->orderBy('id')->lockForUpdate()->get() as $part) {
                $this->review($db, $part);
                $touched[] = (int) $part->id;
            }
        }

        if ($depth >= self::MAX_DEPTH) {
            return $touched;
        }

        $dependents = $db->table(FxQueries::ENTRIES)->where(static fn ($q) => $q->where('settles_id', $id)->orWhere('corrects_id', $id))
            ->orderBy('id')->lockForUpdate()->get();

        foreach ($dependents as $dependent) {
            $record = $this->queries->current($db, $dependent, true);

            if ($record->corrects !== null && $record->valued() === null) {
                $this->follow($db, $dependent);
            }

            $touched = [...$touched, ...$this->settle($db, (int) $dependent->id, $id, $depth + 1)];
        }

        return array_values(array_unique($touched));
    }

    /** Opens, replaces or closes the review of an entry, whichever its present state asks for. */
    private function review(DbConnection $db, object $head): void
    {
        $record = $this->queries->current($db, $head, true);
        $proposal = $db->table(FxQueries::REVISIONS)->where('entry_id', $head->id)->where('status', FxRecord::PROPOSED)->lockForUpdate()->first();
        $findings = $proposal === null ? $this->findingsOf($db, $head, $record)
            : [FxFindings::RATE_CHANGED => $this->change($record, $this->queries->hydrate($head, $proposal, $db, true))];
        $revision = $proposal === null ? $record->revision : (int) $proposal->revision;
        $code = array_key_first($findings);
        $hash = Jcs::hash($findings);
        $reviews = $db->table(FxQueries::REVIEWS)->where('entry_id', $head->id)->orderBy('id')->lockForUpdate()->get();
        $open = $reviews->whereNull('closed_at')->first();
        // What the accountant took over stays there: a rate that arrives later must not get it posted a second time.
        $decided = $reviews->firstWhere('action', FxReviews::EXTERNAL);

        // An explanation holds as long as the same numbers are in question.
        if ($decided === null && $proposal === null && $code !== null) {
            $decided = $reviews->where('action', FxReviews::EXPLAIN)->where('findings_hash', $hash)->last();
        }

        if ($open !== null && $proposal === null && $open->findings_hash === $hash && (int) $open->revision !== $revision) {
            // The same question about a newer revision keeps its age.
            $db->table(FxQueries::REVIEWS)->where('id', $open->id)->update(['revision' => $revision]);
            $open->revision = $revision;
        }

        if ($open !== null && ($code === null || $decided !== null || $open->findings_hash !== $hash || (int) $open->revision !== $revision)) {
            $db->table(FxQueries::REVIEWS)->where('id', $open->id)
                ->update(['closed_at' => Carbon::now(), 'action' => $code === null ? 'cleared' : 'replaced', 'actor' => 'system']);
            $open = null;
        }

        if ($open === null && $code !== null && $decided === null) {
            $db->table(FxQueries::REVIEWS)->insert(['entry_id' => $head->id, 'revision' => $revision, 'code' => $code,
                'findings' => self::json($findings), 'findings_hash' => $hash, 'opened_at' => Carbon::now()]);
        }

        $db->table(FxQueries::ENTRIES)->where('id', $head->id)
            ->update(['review_code' => $decided === null ? $code : null, 'decision' => $decided?->action]);
    }

    /** @return array<string, array<string, string>> */
    private function findingsOf(DbConnection $db, object $head, FxRecord $record): array
    {
        $targetId = $head->settles_id ?? $head->corrects_id;
        $target = $targetId === null ? null : $this->queries->current($db, $this->head($db, (int) $targetId), true);

        if ($target === null || $head->settles_id === null) {
            return $this->findings->of($record, $target);
        }

        $before = FxQueries::before($db, $head, true);

        return $this->findings->of($record, $target, $before, $this->openFor($db, $head, $record, $target, $before));
    }

    /**
     * How much of its target a part may settle: what is open. How much it may take back: what was settled, also by
     * parts linked later, less what others took back before it; the whole amount while no settlement is known.
     */
    private function openFor(DbConnection $db, object $head, FxRecord $record, FxRecord $target, int $before): int
    {
        $sign = $record->direction === FxEntry::OUT ? -1 : 1;

        if ($record->direction === $target->settledBy()) {
            return $target->original->amount_minor - $sign * $before;
        }

        $settled = $taken = 0;

        foreach ($db->table(FxQueries::ENTRIES)->where('settles_id', $head->settles_id)->where('id', '!=', $head->id)->sharedLock()->get(['settles_seq', 'applied_minor']) as $part) {
            $amount = $sign * (int) $part->applied_minor;

            if ($amount < 0) {
                $settled -= $amount;
            } elseif ((int) $part->settles_seq < (int) $head->settles_seq) {
                $taken += $amount;
            }
        }

        return ($settled === 0 ? $target->original->amount_minor : $settled) - $taken;
    }

    /** @return array<string, string> the numbers of a proposal beside the recorded ones */
    private function change(FxRecord $recorded, FxRecord $proposed): array
    {
        $text = static fn (?Money $money): string => $money === null ? 'unknown' : FxFindings::text($money);
        $facts = static fn (FxRecord $r): array => [
            'value' => $text($r->valued()),
            'original' => $text($r->original),
            'rate' => $r->rate?->text() ?? 'unknown',
            'applied' => $text($r->applied),
            'direction' => $r->direction,
            'fees' => $r->fees === null ? 'unknown' : (implode(', ', array_map(static fn ($f) => "{$f->kind} {$f->direction} {$text($f->money)}", $r->fees)) ?: 'none'),
            'rounding' => $text($r->rounding),
            'net' => $text($r->net),
        ];
        $new = $facts($proposed);
        $out = [];

        foreach ($facts($recorded) as $name => $old) {
            if ($name === 'value' || $old !== $new[$name]) {
                $out["recorded_{$name}"] = $old;
                $out["reported_{$name}"] = $new[$name];
            }
        }

        return $out;
    }

    /** @param array<int> $entries whose orders' parked deliveries become due */
    private function wake(DbConnection $db, array $entries): void
    {
        $keys = [];

        foreach ($entries === [] ? [] : $db->table(FxQueries::ENTRIES)->whereIn('id', $entries)->whereNotNull('orders')->lockForUpdate()->pluck('orders') as $orders) {
            foreach (json_decode((string) $orders, true, 8, JSON_THROW_ON_ERROR) as $order) {
                $keys[] = Subject::of($order)->key();
            }
        }

        $keys = array_unique($keys);
        sort($keys);

        foreach ($keys as $key) {
            Parking::wakeKey($db, $key, Carbon::now());
        }
    }

    private function head(DbConnection $db, int $id): object
    {
        return $db->table(FxQueries::ENTRIES)->where('id', $id)->lockForUpdate()->first();
    }

    private function currentRow(DbConnection $db, object $head): object
    {
        return $db->table(FxQueries::REVISIONS)->where('entry_id', $head->id)->where('revision', $head->current_revision)->lockForUpdate()->first();
    }

    /** @return array<string, mixed> */
    private static function data(object $row): array
    {
        return json_decode((string) $row->data, true, 16, JSON_THROW_ON_ERROR);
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
