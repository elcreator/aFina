<?php

namespace Elcreator\aFina\Settings;

use Elcreator\aFina\Security\SecretMask;
use Illuminate\Database\Connection as DbConnection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Changes accounting settings by decisions: preview() shows what would change, apply() stores exactly that, all
 * settings of the set or none, at once or on a later business date, and revert() proposes an earlier version again.
 *
 * A change touches settings only. It rewrites no document, entry or earlier version, and it queues, retries and wakes
 * nothing: work that stopped before stays stopped until somebody runs it again.
 */
final class SettingChanges
{
    /** How long a due change is tried again after its first fault, and work waits for it, before a person decides. */
    public const HOLD_SECONDS = 900;

    private LoggerInterface $logger;

    public function __construct(
        private SettingKinds $kinds,
        private SettingHistory $history,
        private SettingRecorder $recorder,
        private SettingImpacts $impacts,
        ?LoggerInterface $logger = null,
    ) {
        $this->logger = $logger ?? new NullLogger();
    }

    /**
     * What the proposals would change. Writes nothing. A setting that cannot be changed, such as one set in a
     * configuration file, is shown with its problem; the whole set is then not applicable.
     *
     * @param list<SettingProposal> $proposals
     * @param ?EffectiveDate $effective null: at once
     * @throws SettingException INVALID for a set without settings or with one twice, NOT_FUTURE, NOT_FOUND for an unknown kind
     */
    public function preview(array $proposals, ?EffectiveDate $effective = null): SettingPreview
    {
        $this->ready();

        if ($proposals === []) {
            throw new SettingException(SettingException::INVALID, 'Name at least one setting.');
        }

        if ($effective !== null && $effective->at <= SettingClock::now()) {
            throw new SettingException(SettingException::NOT_FUTURE, "{$effective->date} has begun already in {$effective->timeZone}. Choose a later date, or apply the change now.");
        }

        $items = [];

        foreach ($proposals as $proposal) {
            if (isset($items[$proposal->key->hash])) {
                throw new SettingException(SettingException::INVALID, 'A setting is listed twice.', $proposal->key);
            }

            $items[$proposal->key->hash] = $this->item($proposal, $effective !== null);
        }

        // One order for everybody, so two sets with the same settings never lock each other out.
        ksort($items);
        $items = array_values($items);

        return new SettingPreview($this->token($items, $proposals, $effective), $items, $effective);
    }

    /**
     * Applies the proposals if nothing they touch moved since the preview with this token, or stores them for their
     * date. The same call again, such as a form sent twice, returns the first decision and changes nothing.
     *
     * @param list<SettingProposal> $proposals the ones previewed
     * @param string $actor `manager:5`, `console`, ...
     * @param ?string $reason null when none was given
     * @param ?int $reverts the change this one takes back, see revert()
     * @throws SettingException STALE, MANAGED, INVALID, NOTHING, SCHEDULED, HIDDEN; nothing is stored then
     */
    public function apply(array $proposals, string $token, string $actor, ?string $reason = null, ?EffectiveDate $effective = null, ?int $reverts = null): SettingChange
    {
        $this->ready();
        $this->outsideTransactions();

        if (trim($actor) === '') {
            throw new SettingException(SettingException::INVALID, 'A change needs the person or process that decides it.');
        }

        $decision = new SettingDecision($actor, $reason, SettingDecision::DECISION);

        // First what was due before: a change of today comes after it.
        $this->activateDue();

        // Sent again, perhaps after its date came: the decision was taken once.
        if (($done = $this->applied($proposals, $token, $decision, $effective)) !== null) {
            return $done;
        }

        $preview = $this->preview($proposals, $effective);

        if (!hash_equals($preview->token, $token)) {
            throw self::stale();
        }

        foreach ($preview->items as $item) {
            if ($item->problem !== null) {
                throw $item->problem;
            }
        }

        if (!$preview->applicable()) {
            throw new SettingException(SettingException::NOTHING, 'The settings have these values already.');
        }

        try {
            [$change, $mine] = $this->db()->transaction(fn (DbConnection $db) => $this->store($db, $preview, $decision, $reverts));
        } catch (UniqueConstraintViolationException $e) {
            throw self::stale($e);
        }

        if ($mine && $change->status === SettingChange::APPLIED) {
            $this->afterwards($preview->items, $decision);
        }

        return $change;
    }

    /**
     * The proposals that give the settings of a change the values they had before it. Preview and apply them like any
     * other change, with $reverts: a revert is a new version, and the earlier ones stay.
     *
     * @return list<SettingProposal>
     * @throws SettingException NOT_FOUND, or HIDDEN when an earlier value was hidden and has changed since
     */
    public function revert(int $changeId): array
    {
        $out = [];

        foreach ($this->history->revisionsOf($changeId) as $revision) {
            if ($revision->revision > 1) {
                $out[] = $this->proposal($revision->key, $revision->revision - 1);
            } elseif ($revision->diff !== null) {
                // The change added the setting.
                $out[] = new SettingProposal($revision->key, null);
            }
        }

        return $out === [] ? throw new SettingException(SettingException::NOT_FOUND, "Change {$changeId} has no earlier version to go back to.") : $out;
    }

    /** The proposal that gives a setting the value of one of its earlier versions. */
    public function proposal(SettingKey $key, int $revision): SettingProposal
    {
        $version = $this->history->revision($key, $revision) ?? throw new SettingException(SettingException::NOT_FOUND, "The setting has no version {$revision}.", $key);

        return new SettingProposal($key, $this->real($version, $this->kinds->get($key->kind)->read($key)));
    }

    /**
     * The value of a recorded version with its hidden places filled in from the setting as it is now, which is possible
     * while they have not changed since, neither in a later version nor past aFina.
     *
     * @throws SettingException HIDDEN
     */
    public function real(SettingRevision $version, SettingState $current): mixed
    {
        if ($version->hidden === []) {
            return $version->value;
        }

        $later = $this->db()->table('afina_setting_revisions')->where('target', $version->key->hash)->where('revision', '>', $version->revision)->pluck('diff');

        foreach ($later as $diff) {
            foreach ($diff === null ? [] : json_decode((string) $diff, true, SettingRedactor::DEPTH, JSON_THROW_ON_ERROR) as $place) {
                foreach ($version->hidden as $hidden) {
                    if ($place['path'] === $hidden || str_starts_with($hidden, $place['path'] . '/')) {
                        throw new SettingException(SettingException::HIDDEN, "The value of {$hidden} in version {$version->revision} was hidden and has changed since: enter it again.", $version->key);
                    }
                }
            }
        }

        $moved = $this->recorder->moved($version, $current, $this->history->latest($version->key)->version ?? $version->version);

        if ($moved !== []) {
            throw new SettingException(SettingException::HIDDEN, "The value of {$moved[0]} in version {$version->revision} was hidden and may have changed past aFina since: enter it again.", $version->key);
        }

        return SettingRedactor::restore($version->value, $current->value, $version->hidden);
    }

    /**
     * Applies the changes whose date has come, each with all its settings or none. One that no longer fits, because a
     * setting was changed meanwhile or its value is refused now, is left for a person (SettingReviews) and nothing of
     * it is applied. One that meets a fault, such as a database that is not writable, is tried again at every call for
     * HOLD_SECONDS and then left for a person too; until then overdue() names it. Safe to run twice at once.
     *
     * @return array{applied: list<int>, review: list<int>}
     */
    public function activateDue(): array
    {
        $report = ['applied' => [], 'review' => []];

        if (!$this->history->installed()) {
            return $report;
        }

        $this->outsideTransactions();

        foreach ($this->overdue() as $id) {
            try {
                $done = $this->db()->transaction(fn (DbConnection $db) => $this->activate($db, $id));
            } catch (SettingException|UniqueConstraintViolationException $e) {
                $refused = $e instanceof SettingException ? $e : self::stale($e);

                if ($this->leaveToPerson($id, $refused)) {
                    $report['review'][] = $id;
                }

                continue;
            } catch (\Throwable $e) {
                if ($this->failed($id, $e)) {
                    $report['review'][] = $id;
                }

                continue;
            }

            if ($done !== null) {
                $report['applied'][] = $id;
                $this->afterwards(...$done);
            }
        }

        return $report;
    }

    /**
     * The changes whose date has come and that are still not applied. After activateDue() these are the ones it could
     * not apply for the moment: work that started now would use the settings from before.
     *
     * @return list<int>
     */
    public function overdue(): array
    {
        return !$this->history->installed() ? [] : $this->db()->table('afina_setting_changes')->where('status', SettingChange::SCHEDULED)
            ->where('effective_at', '<=', SettingClock::write(SettingClock::now()))->orderBy('effective_at')->orderBy('id')->pluck('id')->map(static fn ($id) => (int) $id)->all();
    }

    private function leaveToPerson(int $id, SettingException $why): bool
    {
        $marked = $this->db()->table('afina_setting_changes')->where('id', $id)->where('status', SettingChange::SCHEDULED)->update([
            'status' => SettingChange::NEEDS_REVIEW, 'code' => $why->reason, 'message' => SecretMask::redact($why->getMessage(), 500),
        ]) === 1;

        if ($marked) {
            $this->logger->warning('aFina: a planned change of settings was not applied on its date.', ['change' => $id, 'reason' => $why->reason]);
        }

        return $marked;
    }

    /** A fault, perhaps of the moment only: the change stays due, but not for ever. @return bool whether it went to a person */
    private function failed(int $id, \Throwable $e): bool
    {
        try {
            $now = SettingClock::now();
            $change = fn () => $this->db()->table('afina_setting_changes')->where('id', $id)->where('status', SettingChange::SCHEDULED);
            $since = $change()->value('failing_since');

            if ($since !== null && $now->getTimestamp() - SettingClock::read($since)->getTimestamp() >= self::HOLD_SECONDS) {
                return $this->leaveToPerson($id, new SettingException(SettingException::FAILED,
                    'The change could not be applied for ' . intdiv(self::HOLD_SECONDS, 60) . ' minutes (' . $e::class . ').'));
            }

            if ($since === null) {
                $change()->update(['failing_since' => SettingClock::write($now), 'code' => SettingException::FAILED,
                    'message' => 'The change could not be applied yet (' . $e::class . ') and is tried again.']);
            }
        } catch (\Throwable) {
            // The same fault may hit this write: the change stays due all the same.
            $since = null;
        }

        // Not at every attempt: a polling run makes one each second.
        if ($since === null) {
            $this->logger->error('aFina: a planned change of settings could not be applied; it is tried again.', ['change' => $id, 'error' => $e::class]);
        }

        return false;
    }

    /**
     * Withdraws a change that waits for its date, or closes one that needs review. Nothing is applied.
     *
     * @throws SettingException NOT_FOUND when it does not wait any more
     */
    public function cancel(int $changeId, string $actor, ?string $reason = null): SettingChange
    {
        $this->ready();
        $by = new SettingDecision($actor, $reason);
        $closed = $this->db()->table('afina_setting_changes')->where('id', $changeId)->whereIn('status', [SettingChange::SCHEDULED, SettingChange::NEEDS_REVIEW])
            ->update(['status' => SettingChange::CANCELLED, 'closed_by' => $by->actor, 'closed_reason' => $by->reason, 'closed_at' => SettingClock::write(SettingClock::now())]);

        if ($closed !== 1) {
            throw new SettingException(SettingException::NOT_FOUND, "Change {$changeId} does not wait for its date or a review.");
        }

        return $this->history->change($changeId);
    }

    /**
     * Records the watched settings that were changed past aFina or in their files since the last look.
     *
     * @return int how many settings are watched
     */
    public function observe(): int
    {
        $this->ready();
        $seen = 0;

        foreach ($this->kinds->all() as $kind) {
            try {
                foreach ($kind->watched() as $key) {
                    $seen++;

                    // Locked only when there is something to record: this runs every minute.
                    if ($this->recorder->isCurrent($key, $kind->read($key))) {
                        continue;
                    }

                    $this->db()->transaction(fn () => $this->recorder->observe($key, $kind->read($key, true)));
                }
            } catch (\Throwable $e) {
                $this->logger->warning('aFina could not compare settings with their history.', ['kind' => $kind->kind(), 'error' => $e::class]);
            }
        }

        return $seen;
    }

    private function item(SettingProposal $proposal, bool $later): SettingPreviewItem
    {
        $key = $proposal->key;
        $kind = $this->kinds->get($key->kind);
        $current = $kind->read($key);
        $last = $this->history->latest($key);
        $shown = SettingRedactor::redact($current->value, $current->secrets, $last->hidden ?? [], $current->openText);
        $open = $this->history->open($key);
        $problem = null;
        $value = null;
        $submitted = SettingRedactor::stored($proposal->value);

        try {
            $value = SettingRedactor::restore($submitted, $current->value, $shown->hidden);

            if ($current->managedBy !== SettingState::MANAGER) {
                throw new SettingException(SettingException::MANAGED, $current->managedBy === SettingState::FILE
                    ? 'The setting is set in a configuration file and is changed there' . ($current->where === '' ? '.' : ": {$current->where}.")
                    : 'The setting is kept by a hosted service and is changed there.', $key);
            }

            $value = SettingRedactor::stored($kind->validate($key, $value, $current, true));
        } catch (SettingException $e) {
            $problem = $e;
        }

        $hiddenMask = $problem?->reason === SettingException::HIDDEN;
        // A value that could not be filled in is still searched: a form must not carry the secret typed beside the mask.
        $proposed = SettingRedactor::redact($value === null && $problem !== null ? $submitted : $value, $current->secrets, $shown->hidden, $current->openText);
        $diff = $hiddenMask ? [] : SettingRedactor::diff($current->value, $value, $shown, $proposed);

        if ($problem === null && $later) {
            $problem = match (true) {
                $diff !== [] && array_filter($open, static fn (SettingChange $c) => $c->status === SettingChange::SCHEDULED) !== [] => new SettingException(SettingException::SCHEDULED,
                    "Change {$open[0]->id} of this setting waits for its date already; withdraw it first.", $key),
                array_filter($diff, static fn (array $place) => isset($place['hidden'])) !== [] => new SettingException(SettingException::HIDDEN,
                    'A hidden value cannot wait for a date, because it is not kept: change it at once and leave it out here.', $key),
                default => null,
            };
        }

        return new SettingPreviewItem($key, $current, $value, $shown, $proposed, $diff, $problem, $diff === [] ? [] : $this->impacts->of($key, $diff), $open, $last?->revision,
            $last !== null && !$this->recorder->isCurrent($key, $current));
    }

    /** @return array{0: SettingChange, 1: bool} the change, and whether this call made it */
    private function store(DbConnection $db, SettingPreview $preview, SettingDecision $decision, ?int $reverts): array
    {
        $states = [];
        $bases = [];
        $plan = self::plan($preview);

        foreach ($preview->items as $i => $item) {
            $states[$i] = $this->kinds->get($item->key->kind)->read($item->key, true);

            if ($this->base($item->key, $states[$i], $item->shownCurrent->hidden) !== $this->base($item->key, $item->current, $item->shownCurrent->hidden)) {
                // The same form sent twice at once: the other call won.
                $twin = $this->byPlan($plan, $decision);

                return $twin === null ? throw self::stale() : [$twin, false];
            }
        }

        $effective = $preview->effective;

        if ($effective !== null) {
            // A date changes no setting, so a second call is not caught above.
            if (($twin = $this->byPlan($plan, $decision)) !== null) {
                return [$twin, false];
            }

            foreach ($preview->items as $item) {
                if ($item->changes() && array_filter($this->history->open($item->key), static fn (SettingChange $c) => $c->status === SettingChange::SCHEDULED) !== []) {
                    throw new SettingException(SettingException::SCHEDULED, 'Another change of this setting waits for its date; withdraw it first.', $item->key);
                }
            }

            foreach ($preview->items as $i => $item) {
                // What the plan is based on is in the history before its date.
                $bases[$item->key->hash] = $this->recorder->observe($item->key, $states[$i])?->revision;
            }
        }

        $now = SettingClock::write(SettingClock::now());
        $json = static fn (array $data) => json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES, SettingRedactor::DEPTH);
        $changed = array_filter($preview->items, static fn (SettingPreviewItem $item) => $item->changes());
        $id = (int) $db->table('afina_setting_changes')->insertGetId([
            'status' => $effective === null ? SettingChange::APPLIED : SettingChange::SCHEDULED,
            'origin' => SettingDecision::DECISION,
            'actor_id' => $decision->actor,
            'reason' => $decision->reason,
            'token' => $plan,
            'effective_on' => $effective?->date,
            'time_zone' => $effective?->timeZone,
            'effective_at' => $effective === null ? null : SettingClock::write($effective->at),
            'decided_at' => $now,
            'applied_at' => $effective === null ? $now : null,
            'impact' => $json(array_values(array_map(static fn (SettingPreviewItem $item) => ['setting' => $item->key->toArray(), 'impact' => array_map(static fn (SettingImpact $i) => $i->toArray(), $item->impact)], $changed))),
            'proposal' => $effective === null ? null : $json(array_values(array_map(fn (SettingPreviewItem $item) => [
                'key' => $item->key->toArray(),
                'label' => $item->current->label,
                'value' => $item->shownValue->value,
                'hidden' => $item->shownValue->hidden,
                'diff' => $item->diff,
                'base' => $this->base($item->key, $item->current, $item->shownCurrent->hidden, false),
                'base_hidden' => $item->shownCurrent->hidden,
                'base_revision' => $bases[$item->key->hash],
            ], $preview->items))),
            'reverts_id' => $reverts,
        ]);

        foreach ($preview->items as $i => $item) {
            if ($effective === null && $item->changes()) {
                $this->write($item->key, $item->value, $states[$i], $decision, $id);
            }
        }

        return [$this->history->change($id), true];
    }

    /** @return array{0: list<SettingPreviewItem|SettingKey>, 1: SettingDecision}|null null when another run had it */
    private function activate(DbConnection $db, int $id): ?array
    {
        $row = $db->table('afina_setting_changes')->where('id', $id)->lockForUpdate()->first();

        if ($row === null || $row->status !== SettingChange::SCHEDULED) {
            return null;
        }

        $change = SettingChange::fromRow($row);
        $decision = new SettingDecision($change->actor, $change->reason, SettingDecision::DECISION, $id, $change->effectiveAt);
        $work = [];

        foreach ($change->proposal as $item) {
            $key = SettingKey::fromArray($item['key']);
            $kind = $this->kinds->get($key->kind);
            $state = $kind->read($key, true);

            if ($state->managedBy !== SettingState::MANAGER) {
                throw new SettingException(SettingException::MANAGED, 'A setting of the change is managed elsewhere now.', $key);
            }

            $based = $item['base_hidden'] === [] || $item['base_revision'] === null ? null : $this->history->revision($key, $item['base_revision']);

            // base() has compared the revision number already.
            if ($this->base($key, $state, $item['base_hidden'], false) !== $item['base'] || ($based !== null && $this->recorder->moved($based, $state, $state->version, $item['base_hidden']) !== [])) {
                throw new SettingException(SettingException::STALE, 'A setting of the change was changed after the decision.', $key);
            }

            if ($item['diff'] === []) {
                continue;
            }

            $value = SettingRedactor::restore($item['value'], $state->value, $item['hidden']);

            if (SettingRedactor::fingerprint(SettingRedactor::stored($kind->validate($key, $value, $state, false))) !== SettingRedactor::fingerprint($value)) {
                throw new SettingException(SettingException::RULES_CHANGED, 'The installed package would store another value than the one decided.', $key);
            }

            $work[] = [$key, $value, $state];
        }

        foreach ($work as [$key, $value, $state]) {
            $this->write($key, $value, $state, $decision, $id);
        }

        $db->table('afina_setting_changes')->where('id', $id)->update(['status' => SettingChange::APPLIED, 'applied_at' => SettingClock::write(SettingClock::now()),
            'failing_since' => null, 'code' => null, 'message' => null]);

        return [array_column($work, 0), $decision];
    }

    private function write(SettingKey $key, mixed $value, SettingState $state, SettingDecision $decision, int $changeId): void
    {
        $this->kinds->get($key->kind)->write($key, $value, $state, new SettingDecision($decision->actor, $decision->reason, $decision->origin, $changeId, $decision->inForceAt));

        // A kind that forgets to record would leave a change without a version.
        if (!$this->db()->table('afina_setting_revisions')->where('target', $key->hash)->where('change_id', $changeId)->exists()) {
            throw new \LogicException("The setting kind {$key->kind} did not record its write.");
        }
    }

    /** @param list<SettingPreviewItem|SettingKey> $items */
    private function afterwards(array $items, SettingDecision $decision): void
    {
        foreach ($items as $item) {
            if ($item instanceof SettingPreviewItem && !$item->changes()) {
                continue;
            }

            $key = $item instanceof SettingPreviewItem ? $item->key : $item;

            try {
                $this->kinds->get($key->kind)->applied($key, $decision);
            } catch (\Throwable $e) {
                $this->logger->warning('aFina: a setting was changed, but the check after it failed.', ['kind' => $key->kind, 'error' => $e::class]);
            }
        }
    }

    /** The decision a repeated call asks for again; null when there is none. @param list<SettingProposal> $proposals */
    private function applied(array $proposals, string $token, SettingDecision $decision, ?EffectiveDate $effective): ?SettingChange
    {
        [$plan, $request] = explode('-', $token . '-', 3);

        return $request !== '' && hash_equals(self::request($proposals, $effective), $request) ? $this->byPlan($plan, $decision) : null;
    }

    private function byPlan(?string $plan, SettingDecision $decision): ?SettingChange
    {
        $row = $plan === null ? null : $this->db()->table('afina_setting_changes')->where('token', $plan)->where('actor_id', $decision->actor)
            ->where('status', '!=', SettingChange::CANCELLED)->orderByDesc('id')->first();

        return $row === null ? null : SettingChange::fromRow($row);
    }

    /**
     * `<plan>-<request>`: what the settings are and would become, then what was asked for. Only the plan is stored,
     * and it knows hidden values by their mask; the request would let somebody guess a short one.
     *
     * @param list<SettingPreviewItem> $items sorted
     * @param list<SettingProposal> $proposals
     */
    private function token(array $items, array $proposals, ?EffectiveDate $effective): string
    {
        $plan = array_map(fn (SettingPreviewItem $item) => [$item->key->hash, $this->base($item->key, $item->current, $item->shownCurrent->hidden), SettingRedactor::fingerprint($item->shownValue->value)], $items);

        return hash('sha256', json_encode([$plan, $effective?->date, $effective?->timeZone], JSON_THROW_ON_ERROR)) . '-' . self::request($proposals, $effective);
    }

    /** @param list<SettingProposal> $proposals */
    private static function request(array $proposals, ?EffectiveDate $effective): string
    {
        $wanted = [];

        foreach ($proposals as $proposal) {
            $wanted[$proposal->key->hash] = SettingRedactor::fingerprint(SettingRedactor::stored($proposal->value));
        }

        ksort($wanted);

        return hash('sha256', json_encode([$wanted, $effective?->date, $effective?->timeZone], JSON_THROW_ON_ERROR));
    }

    /** The part of the token kept with the decision; none when a hidden value changes, as two such changes look alike. */
    private static function plan(SettingPreview $preview): ?string
    {
        foreach ($preview->items as $item) {
            if (array_filter($item->diff, static fn (array $place) => isset($place['hidden'])) !== []) {
                return null;
            }
        }

        return explode('-', $preview->token)[0];
    }

    /**
     * What a decision was based on. A plan for later ignores the setting's own revision number, which other writes
     * raise too, unless part of the value is hidden and only the number tells of a change there. It has no marks of
     * hidden values, as the key may be another one by then; activate() compares those.
     *
     * @param list<string> $hidden
     */
    private function base(SettingKey $key, SettingState $state, array $hidden, bool $strict = true): string
    {
        $shown = SettingRedactor::redact($state->value, $state->secrets, $hidden, $state->openText);

        return hash('sha256', json_encode([$strict || $shown->hidden !== [] ? $state->version : null, $state->managedBy, SettingRedactor::fingerprint($shown->value),
            $strict ? $this->recorder->seal($key, $state->value, $shown->hidden) : []], JSON_THROW_ON_ERROR));
    }

    private static function stale(?\Throwable $previous = null): SettingException
    {
        return new SettingException(SettingException::STALE, 'The settings changed since the preview; nothing was stored. Look at a new preview.', previous: $previous);
    }

    private function ready(): void
    {
        if (!$this->history->installed()) {
            throw new SettingException(SettingException::NOT_FOUND, 'Run the aFina migrations first.');
        }
    }

    private function outsideTransactions(): void
    {
        // A caller's rollback would take back a decision that was already acted on.
        if ($this->db()->transactionLevel() > 0) {
            throw new \LogicException('Change settings outside database transactions.');
        }
    }

    private function db(): DbConnection
    {
        return DB::connection();
    }
}
