<?php

namespace Elcreator\aFina\Reconciliation;

use Carbon\Carbon;
use Elcreator\aFina\Delivery\Subject;
use Elcreator\aFina\Events\EventValidator;
use Elcreator\aFina\Events\Jcs;
use Elcreator\aFina\Events\Timestamp;
use Elcreator\aFina\Privacy\Erasures;
use Elcreator\aFina\Security\SecretMask;
use Illuminate\Database\Connection as DbConnection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Keeps what both sides of a linked entity looked like, what they agreed on and who decided about a difference.
 * Optional: a connector that does not call it works as before.
 *
 * It only records. It calls no service, publishes nothing, wakes no delivery and starts no job; a write to the
 * service is the connector's, and only announced here (beginWrite()).
 *
 * Every change of a record is one revision with one row of history. Who reads first asks token() and who writes
 * first names the revision it saw, so neither a slow poll nor a second worker can undo what happened meanwhile.
 *
 * Each call is one transaction on the kernel connection and joins the caller's when one is open.
 */
final class Reconciliation
{
    /** One side is proven deleted. */
    public const MISSING = 'RECONCILE_MISSING';
    /** Both sides changed. */
    public const CONFLICT = 'RECONCILE_CONFLICT';
    /** The service changed something it does not own. */
    public const EXTERNAL_CHANGE = 'RECONCILE_EXTERNAL_CHANGE';
    /** The sides differ and nothing was agreed before. */
    public const NO_BASELINE = 'RECONCILE_NO_BASELINE';
    /** The shop changed after a person accepted a difference: an export would undo what was accepted. */
    public const ACCEPTED_AT_RISK = 'RECONCILE_ACCEPTED_AT_RISK';
    /** A required field cannot be compared. */
    public const FIELDS_UNKNOWN = 'RECONCILE_FIELDS_UNKNOWN';
    /** The service refuses to show the entity, or does not know it while nothing proves that it would say so. */
    public const UNREADABLE = 'RECONCILE_UNREADABLE';

    /** The action that agrees on the pair as it is. */
    public const ACCEPT = 'accept';

    /** The form of a decision's action. @internal */
    public const ACTION = '/^[a-z][a-z0-9_.]{1,63}$/D';

    public const WRITE_SECONDS = 900;

    private const MAX_INPUT = 2000;
    private const BACKOFF_SECONDS = 300;
    private const BACKOFF_MAX_SECONDS = 86400;

    private ReconciliationQueries $queries;

    public function __construct(private Values $values, ?ReconciliationQueries $queries = null, private ?string $connection = null)
    {
        $this->queries = $queries ?? new ReconciliationQueries($connection);
    }

    /**
     * Where the history stands now. Ask it before the first side is read and pass it to observe(): what changed on the
     * record after it makes the reading stale.
     */
    public function token(): int
    {
        return (int) $this->db()->table(ReconciliationQueries::LOG)->max('id');
    }

    /**
     * Compares both sides as they were just read and records what is new. The same reading again changes nothing.
     *
     * Fields that are equal now, and those the external side owns, are agreed on at once. Anything else the external
     * side changed, and any difference nobody agreed to, opens a review.
     *
     * @param Subject|null $local the linked local entity; null leaves the link as it is
     * @param int $token token() from before the reading
     * @throws ReconciliationException LINKED or ERASED
     */
    public function observe(EntityIdentity $identity, EntitySchema $schema, ?Subject $local, Observation $localSide, Observation $externalSide, int $token): ObserveResult
    {
        return $this->db()->transaction(function (DbConnection $db) use ($identity, $schema, $local, $localSide, $externalSide, $token): ObserveResult {
            $row = $this->link($db, $this->record($db, $identity), $local);

            if (ReconciliationQueries::writing($row)) {
                return $this->dropped($db, $row, ObserveResult::BUSY);
            }

            return (int) $row->log_id > $token ? $this->dropped($db, $row, ObserveResult::STALE) : $this->compare($db, $row, $schema, $localSide, $externalSide);
        });
    }

    /**
     * Agrees on the pair a connector vouches for without a ticket: right after it created the entity there, or from
     * evidence an older version of it kept. A pair that was exported, imported or decided before is never replaced: the
     * new one is compared with it, and an import is ignored.
     *
     * @param bool $imported the pair is older evidence and not from a write just done; the entity is then due for a reading
     * @throws ReconciliationException LINKED or ERASED
     */
    public function agree(EntityIdentity $identity, EntitySchema $schema, ?Subject $local, Observation $localSide, Observation $externalSide, bool $imported = false): ObserveResult
    {
        self::assertPresent($localSide, $externalSide);

        return $this->db()->transaction(function (DbConnection $db) use ($identity, $schema, $local, $localSide, $externalSide, $imported): ObserveResult {
            $row = $this->link($db, $this->record($db, $identity), $local);

            if (ReconciliationQueries::writing($row)) {
                return $this->dropped($db, $row, ObserveResult::BUSY);
            }

            if ($imported) {
                // A reading is newer than any older evidence.
                return $row->classification !== null ? new ObserveResult(ObserveResult::SAME, $this->queries->hydrate($row)) : $this->settle($db, $row, $schema, $localSide, $externalSide, 'imported');
            }

            // A poll may have seen the new entity before its export came here; that agreed on nothing but equal fields.
            $vouched = $db->table(ReconciliationQueries::BASELINES)->where('reconciliation_id', $row->id)->where('origin', '!=', 'compared')->exists();

            return $vouched ? $this->compare($db, $row, $schema, $localSide, $externalSide) : $this->settle($db, $row, $schema, $localSide, $externalSide, 'exported');
        });
    }

    /**
     * Announces a write of the local side, right before it. Until it ends or its time is over, readings of the entity
     * are dropped: they could show one half of it. The same key again, as after a crash, gives the same ticket.
     * Commit it before the write, as others see it only then.
     *
     * A difference that waits for a person refuses the write, unless a decision stands on exactly that difference and
     * the caller names its action.
     *
     * @param int $revision ObserveResult's record->revision the write is based on
     * @param string $key of the attempt, such as the idempotency key of the operation
     * @param string|null $decision the action of the decision that asks for this write
     * @throws ReconciliationException UNKNOWN, STALE, BUSY or BLOCKED
     */
    public function beginWrite(EntityIdentity $identity, int $revision, string $key, ?string $decision = null, int $seconds = self::WRITE_SECONDS): WriteTicket
    {
        if (!EventValidator::boundedString($key, 1, 191) || $seconds < 1) {
            throw new \InvalidArgumentException('A write has a key of 1 to 191 characters and some time.');
        }

        return $this->on('identity_hash', $identity->hash(), function (DbConnection $db, object $row) use ($revision, $key, $decision, $seconds): WriteTicket {
            $until = Timestamp::format(Carbon::now()->addSeconds($seconds));
            $ticket = new WriteTicket((string) $row->uuid, $key);

            if ($row->write_key === $key) {
                $this->update($db, $row, ['write_until' => $until]);

                return $ticket;
            }

            if (ReconciliationQueries::writing($row)) {
                throw new ReconciliationException(ReconciliationException::BUSY, 'Another write of the entity is on its way.');
            }

            self::assertRevision($row, $revision);
            $standing = $this->queries->hydrate($row)->decision;

            if ($row->review_code !== null && ($decision === null || $decision !== ($standing['action'] ?? null))) {
                throw new ReconciliationException(ReconciliationException::BLOCKED, "The entity waits for a decision ({$row->review_code}).");
            }

            if ($row->review_code !== null && $standing['writes'] === false) {
                throw new ReconciliationException(ReconciliationException::BLOCKED, "The decision {$decision} was recorded as one that writes nothing.");
            }

            $this->change($db, $row, 'writing', ['key' => $key, 'decision' => $row->decision_id], ['write_key' => $key, 'write_until' => $until]);

            return $ticket;
        });
    }

    /**
     * The write arrived, as the entity read back from the service shows: both sides agree on this pair now. It never
     * fails over what happened meanwhile. A ticket whose time was over and whose entity was compared since agrees on
     * nothing; the entity is then due for another reading.
     */
    public function finishWrite(WriteTicket $ticket, EntitySchema $schema, Observation $localSide, Observation $externalSide): ObserveResult
    {
        self::assertPresent($localSide, $externalSide);

        return $this->on('uuid', $ticket->recordId, fn (DbConnection $db, object $row): ObserveResult => match (true) {
            $row->write_key === $ticket->key => $this->settle($db, $row, $schema, $localSide, $externalSide, 'exported'),
            default => $this->dropped($db, $row, ReconciliationQueries::writing($row) ? ObserveResult::BUSY : ObserveResult::STALE),
        });
    }

    /**
     * The write did not happen, or nobody knows: the last agreed pair stays, and the next reading finds out. A ticket
     * that is over already changes nothing.
     */
    public function abandonWrite(WriteTicket $ticket, string $reason): void
    {
        $this->on('uuid', $ticket->recordId, function (DbConnection $db, object $row) use ($ticket, $reason): void {
            if ($row->write_key === $ticket->key) {
                $this->change($db, $row, 'write_ended', ['key' => $ticket->key], ['write_key' => null, 'write_until' => null, 'recheck_at' => self::now()], reason: $reason);
            }
        });
    }

    /**
     * Records a person's decision about the difference at `$revision`. One revision takes one decision: the next one,
     * also the same form sent again, is stale.
     *
     * With `$settles` the pair as it was last read becomes the agreed one, and only a new change of either side asks
     * again; what nobody could read stays unknown, and a change of the shop that is no part of the review stays one to
     * export. Without it the difference stays open, and the decision stands on it until either side
     * changes it: the connector can act on it through beginWrite(). A decision itself writes nothing anywhere.
     *
     * @param string $action ACCEPT, or a code of the connector such as `restore_local` or `escalate`
     * @param string $evidence what the decision is based on; no personal data
     * @param array<string, string|bool> $inputs what the person entered for the connector, such as the id to link; no personal data
     * @param bool|null $writes whether beginWrite() may rely on it; null, as before, leaves that to the connector
     * @throws ReconciliationException UNKNOWN, STALE, BUSY, or STATE when there is nothing that could be decided so
     */
    public function decide(string $recordId, int $revision, EntitySchema $schema, string $action, string $actor, string $reason, bool $settles, string $evidence = '', array $inputs = [], ?bool $writes = null): ReconciliationRecord
    {
        $actor = mb_substr(trim($actor), 0, 191);

        if (preg_match(self::ACTION, $action) !== 1 || $actor === '') {
            throw new \InvalidArgumentException('A decision has a lowercase action and an actor.');
        }

        self::assertInputs($inputs);
        $entered = ($inputs === [] ? [] : ['inputs' => $inputs]) + ($writes === null ? [] : ['writes' => $writes]);

        return $this->on('uuid', $recordId, function (DbConnection $db, object $row) use ($revision, $schema, $action, $actor, $reason, $settles, $evidence, $entered): ReconciliationRecord {
            self::assertRevision($row, $revision);

            if (ReconciliationQueries::writing($row)) {
                throw new ReconciliationException(ReconciliationException::BUSY, 'A write of the entity is on its way.');
            }

            if ($row->review_code === null) {
                throw new ReconciliationException(ReconciliationException::STATE, 'There is no difference to decide about.');
            }

            $local = $this->queries->observation($row->local_observation_id);
            $external = $this->queries->observation($row->external_observation_id);
            $columns = [];

            if ($settles) {
                if ($local === null || $external === null || $row->review_code === self::UNREADABLE) {
                    throw new ReconciliationException(ReconciliationException::STATE, 'A side nobody could read cannot be agreed on.');
                }

                $now = Comparator::compare($schema, $local, $external, ...$this->queries->baseline($row->baseline_id));
                $review = $db->table(ReconciliationQueries::REVIEWS)->where('reconciliation_id', $row->id)->whereNull('closed_at')->lockForUpdate()->first();
                $shown = ReconciliationQueries::decode($review->findings)['fields'] ?? [];
                // A change of the shop the person was not asked about is not agreed on.
                $except = $now->missing === [] && $now->restored === [] ? array_diff($now->fieldsOf(Classification::LOCAL_ONLY), $shown) : [];
                $columns = $this->baseline($db, $row, $schema, $local, $external, null, 'decided', array_values($except), array_values(array_diff($shown, $now->unknown())));

                if ($columns === []) {
                    throw new ReconciliationException(ReconciliationException::STATE, 'What is different cannot be read, so it cannot be agreed on.');
                }
            }

            $row = $this->change($db, $row, 'decided', ['action' => $action, 'settles' => $settles, 'code' => $row->review_code, 'classification' => $row->classification,
                'evidence' => trim(SecretMask::redact($evidence, 500)), 'baseline_before' => $row->baseline_id] + $entered + self::ids($row, $columns), $columns, $actor, $reason);

            if (!$settles) {
                return $this->queries->hydrate($this->update($db, $row, ['decision_id' => $row->log_id]));
            }

            $comparison = Comparator::compare($schema, $local, $external, ...$this->queries->baseline($row->baseline_id));

            return $this->queries->hydrate($this->update($db, $row, self::compared($comparison) + $this->review($db, $row, $comparison, $local, $external, $action, $actor, self::reason($reason))));
        });
    }

    /**
     * Asks for a reading of the entity at the next poll, such as from a webhook. Cheap and repeatable; it creates the
     * record of an entity that was linked before its connector used this.
     *
     * @throws ReconciliationException LINKED or ERASED
     */
    public function requestRecheck(EntityIdentity $identity, ?Subject $local = null): ReconciliationRecord
    {
        return $this->db()->transaction(fn (DbConnection $db) => $this->queries->hydrate(
            $this->update($db, $this->link($db, $this->record($db, $identity), $local), ['recheck_at' => self::now(), 'failures' => 0]),
        ));
    }

    /**
     * A list shows the entity with the revision it had at the last reading, and the local side looks as it did then:
     * there is nothing to compare.
     *
     * @param Subject $local the local entity the source links now; another one than the record's is left to observe()
     * @param \Closure(): Observation $readLocal asked only when the external side did not move
     * @return bool false when it has to be read all the same
     * @internal for ReconciliationPoller
     */
    public function touch(EntityIdentity $identity, EntitySchema $schema, string $externalRevision, Subject $local, \Closure $readLocal, int $token): bool
    {
        $query = fn () => $this->db()->table(ReconciliationQueries::RECORDS)->where(['identity_hash' => $identity->hash(), 'external_revision' => $externalRevision])
            ->where('log_id', '<=', $token)->whereNotNull('classification')->whereNull('recheck_at')->whereNull('write_key');
        $row = $query()->first();
        $known = $row?->local_observation_id;

        if ($known === null || !self::linked($row, $local)) {
            return false;
        }

        try {
            $hash = $this->values->snapshot($schema, $readLocal())->hash();
        } catch (\Throwable) {
            return false; // the full reading records what is wrong
        }

        $same = static fn () => $query()->where('local_observation_id', $known);

        // MySQL counts changed rows only, and none changes when the last check was in the same millisecond.
        return $this->db()->table(ReconciliationQueries::OBSERVATIONS)->where('id', $known)->value('content_hash') === $hash
            && ($same()->update(['checked_at' => self::now()]) === 1 || $same()->exists());
    }

    /**
     * A side as snapshot() writes it, with the hidden texts beside their fingerprints. Only to show to a person who
     * may see them; it is never stored.
     *
     * @internal
     */
    public function reveal(EntitySchema $schema, Observation $side): Snapshot
    {
        return $this->values->snapshot($schema, $side, true);
    }

    private function dropped(DbConnection $db, object $row, string $outcome): ObserveResult
    {
        return new ObserveResult($outcome, $this->queries->hydrate($this->update($db, $row, ['recheck_at' => self::now()])));
    }

    private function compare(DbConnection $db, object $row, EntitySchema $schema, Observation $localSide, Observation $externalSide): ObserveResult
    {
        $local = $this->values->snapshot($schema, $localSide);
        $external = $this->values->snapshot($schema, $externalSide);
        $result = Comparator::compare($schema, $local, $external, ...$this->queries->baseline($row->baseline_id));

        if ($result->unreadable !== [] && $result->missing === []) {
            return $this->unreadable($db, $row, ($externalSide->unavailable ?? $localSide->unavailable)->reason ?? Unavailable::ERROR, $result);
        }

        $columns = $this->observations($db, $row, $localSide, $local, $externalSide, $external) + $this->baseline($db, $row, $schema, $local, $external, $result, 'compared');
        $left = isset($columns['baseline_id']) ? Comparator::compare($schema, $local, $external, ...$this->queries->baseline($columns['baseline_id'])) : $result;
        $columns += self::compared($left) + $this->review($db, $row, $left, $local, $external);
        $reading = self::reading($localSide, $externalSide);

        if (array_filter($columns, static fn (mixed $value, string $column) => (string) $row->{$column} !== (string) $value, ARRAY_FILTER_USE_BOTH) === []) {
            return new ObserveResult(ObserveResult::SAME, $this->queries->hydrate($this->update($db, $row, $reading)), $result);
        }

        $data = ['classification' => $result->classification, 'fields' => $result->toArray()['fields']] + self::ids($row, $columns);

        return new ObserveResult(ObserveResult::COMPARED, $this->queries->hydrate($this->change($db, $row, 'compared', $data, $columns + $reading + ['write_key' => null, 'write_until' => null])), $result);
    }

    /** Nothing is known but that nobody could read it: observations, the agreed pair and an open review stay. */
    private function unreadable(DbConnection $db, object $row, string $reason, Comparison $comparison): ObserveResult
    {
        $failures = (int) $row->failures + 1;
        $columns = ['failure' => $reason, 'failures' => $failures,
            'recheck_at' => Timestamp::format(Carbon::now()->addSeconds((int) min(self::BACKOFF_MAX_SECONDS, self::BACKOFF_SECONDS * 2 ** min($failures - 1, 20))))];

        if ($row->review_code === null && in_array($reason, Unavailable::LASTING, true)) {
            $findings = ['reason' => $reason, 'sides' => $comparison->unreadable];
            $row = $this->change($db, $row, 'unreadable', $findings, $columns + $this->open($db, $row, self::UNREADABLE, $findings));
        } else {
            $row = $this->update($db, $row, $columns);
        }

        return new ObserveResult(ObserveResult::UNREADABLE, $this->queries->hydrate($row), $comparison);
    }

    /** Both sides agree on this pair, as the connector vouches. */
    private function settle(DbConnection $db, object $row, EntitySchema $schema, Observation $localSide, Observation $externalSide, string $origin): ObserveResult
    {
        $local = $this->values->snapshot($schema, $localSide);
        $external = $this->values->snapshot($schema, $externalSide);
        $result = Comparator::compare($schema, $local, $external, ...$this->queries->baseline($row->baseline_id));
        $columns = $this->observations($db, $row, $localSide, $local, $externalSide, $external) + $this->baseline($db, $row, $schema, $local, $external, null, $origin);
        $left = Comparator::compare($schema, $local, $external, ...$this->queries->baseline($columns['baseline_id'] ?? $row->baseline_id));
        $columns += self::compared($left) + $this->review($db, $row, $left, $local, $external, $origin);
        $row = $this->change($db, $row, 'agreed', ['origin' => $origin, 'key' => $row->write_key] + self::ids($row, $columns), $columns + ['write_key' => null, 'write_until' => null]
            // Older evidence says nothing about now.
            + ($origin === 'imported' ? ['recheck_at' => self::now()] : self::reading($localSide, $externalSide)));

        return new ObserveResult(ObserveResult::COMPARED, $this->queries->hydrate($row), $result);
    }

    /**
     * Stores the sides that look different from the last time.
     *
     * @return array<string, int>
     */
    private function observations(DbConnection $db, object $row, Observation $localSide, Snapshot $local, Observation $externalSide, Snapshot $external): array
    {
        $columns = [];

        foreach (['local' => [$localSide, $local], 'external' => [$externalSide, $external]] as $side => [$observation, $snapshot]) {
            $known = $row->{"{$side}_observation_id"};

            if ($snapshot->state === Observation::UNAVAILABLE
                || ($known !== null && $db->table(ReconciliationQueries::OBSERVATIONS)->where('id', $known)->sharedLock()->value('content_hash') === $snapshot->hash())) {
                continue;
            }

            $columns["{$side}_observation_id"] = (int) $db->table(ReconciliationQueries::OBSERVATIONS)->insertGetId([
                'reconciliation_id' => $row->id, 'side' => $side, 'state' => $snapshot->state, 'content' => self::json($snapshot->toArray()), 'content_hash' => $snapshot->hash(),
                'evidence' => $observation->evidence === null ? null : self::json($observation->evidence->toArray()), 'source_revision' => $observation->revision,
                'observed_at' => $observation->observedAt, 'created_at' => Carbon::now(),
            ]);
        }

        return $columns;
    }

    /**
     * Stores a new agreed pair when there is something to agree on.
     *
     * @param Comparison|null $comparison agrees only on what it shows as equal or followed; null agrees on the whole pair
     * @param list<string> $except fields that are left as they were agreed
     * @param list<string> $shown fields a person accepts as they are
     * @return array{baseline_id?: int}
     */
    private function baseline(DbConnection $db, object $row, EntitySchema $schema, Snapshot $local, Snapshot $external, ?Comparison $comparison, string $origin, array $except = [], array $shown = []): array
    {
        [$agreedLocal, $agreedExternal, $known] = $this->queries->baseline($row->baseline_id);
        $accepted = [];

        // One deletion, and an entity that came back, is agreed on by a person only.
        if ($comparison !== null && ($comparison->missing !== [] || $comparison->restored !== [])) {
            return [];
        }

        $sides = ['local' => [$local, $agreedLocal], 'external' => [$external, $agreedExternal]];
        $values = ['local' => $agreedLocal->values ?? [], 'external' => $agreedExternal->values ?? []];

        foreach ($schema->fields as $key => $field) {
            $result = $comparison?->fields[$key] ?? null;
            [$equal] = Values::equal($field, $local->value($field), $external->value($field));

            // A write of the shop's own ends what was accepted, and so does a field that is equal again.
            if ($equal !== true && $origin !== 'exported' && $origin !== 'imported' && $field->owner !== FieldSpec::EXTERNAL
                && in_array($key, [...$known, ...$shown], true)) {
                $accepted[] = $key;
            }

            if (in_array($key, $except, true)) {
                continue;
            }

            if ($comparison !== null && ($result === null || (!$result->followed && !in_array($result->classification, [Classification::CONVERGED, Classification::UNCHANGED], true)))) {
                continue;
            }

            $moved = array_map(static fn (array $side) => Values::equal($field, $side[0]->value($field), $side[1]?->value($field))[0] === false, $sides);

            foreach ($sides as $name => [$now]) {
                $merged = Values::merge($field, $now->value($field), $values[$name][$field->storageKey] ?? null, $moved[$name === 'local' ? 'external' : 'local']);

                if ($merged !== null) {
                    $values[$name][$field->storageKey] = $merged;
                }
            }
        }

        $pair = [];

        foreach ($sides as $name => [$now]) {
            $pair[$name] = $now->state === Observation::DELETED ? new Snapshot($now->state) : new Snapshot(Observation::PRESENT, $values[$name]);
        }

        if (($values === ['local' => [], 'external' => []] && $local->state === Observation::PRESENT)
            || ($known === $accepted && $agreedLocal?->hash() === $pair['local']->hash() && $agreedExternal?->hash() === $pair['external']->hash())) {
            return [];
        }

        return ['baseline_id' => (int) $db->table(ReconciliationQueries::BASELINES)->insertGetId([
            'reconciliation_id' => $row->id, 'origin' => $origin, 'local' => self::json($pair['local']->toArray()), 'external' => self::json($pair['external']->toArray()),
            'accepted' => $accepted === [] ? null : self::json($accepted), 'created_at' => Carbon::now(),
        ])];
    }

    /**
     * Opens, keeps, replaces or closes the review of a record. It is replaced when what is to be decided changed, so a
     * payment does not disturb a decision about the content.
     *
     * @return array<string, mixed> columns of the record
     */
    private function review(DbConnection $db, object $row, Comparison $comparison, Snapshot $local, Snapshot $external, string $action = 'cleared', string $actor = 'system', ?string $reason = null): array
    {
        $conflict = $comparison->missing === [] && in_array(Classification::CONFLICTING, $comparison->groups, true);
        $fields = $comparison->undecided();

        // The shop's own changes belong to a conflict too.
        foreach ($conflict ? $comparison->fieldsOf(Classification::LOCAL_ONLY) : [] as $key) {
            if ($comparison->of($comparison->fields[$key]->field->group) === Classification::CONFLICTING) {
                $fields[] = $key;
            }
        }

        $changed = array_filter($fields, static fn (string $key) => $comparison->fields[$key]->externalChanged);
        $code = match (true) {
            $comparison->missing !== [] => self::MISSING,
            $conflict => self::CONFLICT,
            $comparison->restored !== [] || $changed !== [] => self::EXTERNAL_CHANGE,
            $fields !== [] => self::NO_BASELINE,
            $comparison->overwrites !== [] => self::ACCEPTED_AT_RISK,
            $comparison->unknown() !== [] => self::FIELDS_UNKNOWN,
            default => null,
        };

        if ($code === null) {
            $this->close($db, $row, $action, $actor, $reason);

            return ['review_code' => null, 'decision_id' => null];
        }

        $fields = match ($code) {
            self::FIELDS_UNKNOWN => $comparison->unknown(),
            self::ACCEPTED_AT_RISK => array_values(array_unique([...$comparison->overwrites, ...$comparison->fieldsOf(Classification::LOCAL_ONLY)])),
            default => $fields,
        };
        $facts = array_map(static fn (string $key) => [$local->value($comparison->fields[$key]->field), $external->value($comparison->fields[$key]->field)], $fields);

        return $this->open($db, $row, $code, ['fields' => $fields, 'missing' => $comparison->missing, 'restored' => $comparison->restored], $facts, $action, $actor, $reason);
    }

    /**
     * @param array<string, mixed> $findings
     * @param list<mixed> $facts the values it is about; other ones make it another case, and only their hash is stored
     * @return array<string, mixed>
     */
    private function open(DbConnection $db, object $row, string $code, array $findings, array $facts = [], string $action = 'cleared', string $actor = 'system', ?string $reason = null): array
    {
        $hash = Jcs::hash([$findings, $facts]);
        $open = $db->table(ReconciliationQueries::REVIEWS)->where('reconciliation_id', $row->id)->whereNull('closed_at')->lockForUpdate()->first();

        if ($open !== null && $open->code === $code && $open->findings_hash === $hash) {
            return ['review_code' => $code];
        }

        $this->close($db, $row, $action === 'cleared' ? 'replaced' : $action, $actor, $reason);
        $db->table(ReconciliationQueries::REVIEWS)->insert(['reconciliation_id' => $row->id, 'code' => $code, 'findings' => self::json($findings), 'findings_hash' => $hash, 'opened_at' => Carbon::now()]);

        // A new case, also under the same code: it makes a revision of its own.
        return ['review_code' => $code, 'decision_id' => null];
    }

    private function close(DbConnection $db, object $row, string $action, string $actor, ?string $reason): void
    {
        if ($row->review_code !== null) {
            $db->table(ReconciliationQueries::REVIEWS)->where('reconciliation_id', $row->id)->whereNull('closed_at')
                ->update(['closed_at' => Carbon::now(), 'action' => $action, 'actor' => $actor, 'reason' => $reason]);
        }
    }

    /** The record, locked; created when it is the first time. */
    private function record(DbConnection $db, EntityIdentity $identity): object
    {
        $query = static fn () => $db->table(ReconciliationQueries::RECORDS)->where('identity_hash', $identity->hash());

        if (!$query()->exists()) {
            if ((new Erasures())->isEntityErased($identity)) {
                throw new ReconciliationException(ReconciliationException::ERASED, 'The subject was erased; it is not recorded again.');
            }

            // A concurrent creator wins on the unique identity; its row is locked below.
            $db->table(ReconciliationQueries::RECORDS)->insertOrIgnore($identity->toArray() + ['uuid' => (string) Str::uuid(), 'identity_hash' => $identity->hash(),
                'created_at' => Carbon::now(), 'updated_at' => Carbon::now()]);
        }

        return $query()->lockForUpdate()->first();
    }

    private function link(DbConnection $db, object $row, ?Subject $local): object
    {
        if ($local === null) {
            return $row;
        }

        if ($row->local_id === null) {
            return $this->update($db, $row, ['local_source' => $local->source, 'local_type' => $local->entityType, 'local_id' => $local->entityId]);
        }

        if (!self::linked($row, $local)) {
            throw new ReconciliationException(ReconciliationException::LINKED, "The entity is linked to {$row->local_type} {$row->local_id} already; resolve it explicitly.");
        }

        return $row;
    }

    private static function linked(object $row, Subject $local): bool
    {
        return [$row->local_source, $row->local_type, (string) $row->local_id] === [$local->source, $local->entityType, $local->entityId];
    }

    /**
     * @template T
     * @param \Closure(DbConnection, object): T $change
     * @return T
     * @throws ReconciliationException UNKNOWN
     */
    private function on(string $column, string $value, \Closure $change): mixed
    {
        return $this->db()->transaction(static fn (DbConnection $db) => $change($db, $db->table(ReconciliationQueries::RECORDS)->where($column, $value)->lockForUpdate()->first()
            ?? throw new ReconciliationException(ReconciliationException::UNKNOWN, 'The entity has no reconciliation record.')));
    }

    /**
     * One change of a record: the next revision and its row of history.
     *
     * @param array<string, mixed> $data
     * @param array<string, mixed> $columns
     */
    private function change(DbConnection $db, object $row, string $event, array $data, array $columns, string $actor = 'system', ?string $reason = null): object
    {
        $revision = (int) $row->revision + 1;
        $log = $db->table(ReconciliationQueries::LOG)->insertGetId(['reconciliation_id' => $row->id, 'revision' => $revision, 'event' => $event, 'data' => self::json($data),
            'actor' => $actor, 'reason' => self::reason($reason), 'created_at' => Carbon::now()]);

        return $this->update($db, $row, $columns + ['revision' => $revision, 'log_id' => $log]);
    }

    /** @param array<string, mixed> $columns */
    private function update(DbConnection $db, object $row, array $columns): object
    {
        $query = static fn () => $db->table(ReconciliationQueries::RECORDS)->where('id', $row->id);
        $query()->update($columns + ['updated_at' => Carbon::now()]);

        return $query()->lockForUpdate()->first();
    }

    private static function assertRevision(object $row, int $revision): void
    {
        if ((int) $row->revision !== $revision) {
            throw new ReconciliationException(ReconciliationException::STALE, "The entity is at revision {$row->revision}, not {$revision}: read it again.");
        }
    }

    /** A masked id would be acted on as another one, so what looks like a credential is refused and not masked. */
    private static function assertInputs(array $inputs): void
    {
        foreach ($inputs as $key => $value) {
            if (!is_string($key) || (!is_string($value) && !is_bool($value)) || (is_string($value) && strlen($value) > self::MAX_INPUT)) {
                throw new \InvalidArgumentException('The inputs of a decision are texts of at most ' . self::MAX_INPUT . ' bytes or flags, by key.');
            }

            if (is_string($value) && substr_count(SecretMask::redact($value, 2 * self::MAX_INPUT), SecretMask::MASK) > substr_count($value, SecretMask::MASK)) {
                throw new ReconciliationException(ReconciliationException::STATE, "The value of {$key} looks like a credential and is not recorded.");
            }
        }
    }

    private static function assertPresent(Observation ...$sides): void
    {
        foreach ($sides as $side) {
            if ($side->state !== Observation::PRESENT) {
                throw new \InvalidArgumentException('Only two sides that were read can be agreed on; a write nobody could read back is abandonWrite().');
            }
        }
    }

    /** @return array{classification: string, comparison: string} */
    private static function compared(Comparison $comparison): array
    {
        return ['classification' => $comparison->classification, 'comparison' => self::json($comparison->toArray())];
    }

    /** @return array<string, mixed> the columns of a reading that gave an answer */
    private static function reading(Observation $localSide, Observation $externalSide): array
    {
        return ['checked_at' => self::now(), 'recheck_at' => null, 'failure' => null, 'failures' => 0, 'local_revision' => $localSide->revision, 'external_revision' => $externalSide->revision];
    }

    /**
     * @param array<string, mixed> $columns
     * @return array<string, int|null>
     */
    private static function ids(object $row, array $columns): array
    {
        $ids = [];

        foreach (['local_observation' => 'local_observation_id', 'external_observation' => 'external_observation_id', 'baseline' => 'baseline_id'] as $name => $column) {
            $id = $columns[$column] ?? $row->{$column};
            $ids[$name] = $id === null ? null : (int) $id;
        }

        return $ids;
    }

    private static function reason(?string $reason): ?string
    {
        $reason = trim(SecretMask::redact((string) $reason, 500));

        return $reason === '' ? null : $reason;
    }

    /** @param array<array-key, mixed> $value */
    private static function json(array $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private static function now(): string
    {
        return Timestamp::format(Carbon::now());
    }

    private function db(): DbConnection
    {
        return DB::connection($this->connection);
    }
}
