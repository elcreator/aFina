<?php

namespace Elcreator\aFina\Reconciliation;

use Carbon\Carbon;
use Elcreator\aFina\Delivery\Remedy;
use Elcreator\aFina\Review\ResolvesWithActionInputs;
use Elcreator\aFina\Review\ReviewAction;
use Elcreator\aFina\Review\ReviewActionInput;
use Elcreator\aFina\Review\ReviewCase;
use Elcreator\aFina\Review\ReviewException;
use Elcreator\aFina\Review\ReviewItem;
use Elcreator\aFina\Review\ShowsReviewCase;
use Illuminate\Contracts\Translation\Translator;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Psr\Log\LoggerInterface;

/**
 * Review source `reconciliation`: the differences a person has to look at. A case closes by itself once a reading
 * finds both sides as agreed, or by a decision that agrees on the pair as it is; neither writes anything to the service.
 * The id names the review's own row and the revision of its entity: a decision on anything else than what was shown,
 * also the same one sent again, is refused. A connector adds its own decisions with {@see OffersDecisions}.
 */
final class ReconciliationReviews implements ResolvesWithActionInputs, ShowsReviewCase
{
    public const KEY = 'reconciliation';

    /** Read both sides again now. */
    public const RECHECK = 'recheck';

    private const MAX_FIELDS = 12;
    private const MAX_HISTORY = 50;

    public function __construct(
        private Reconciliation $reconciliation,
        private ReconciliationQueries $queries,
        private ReconciliationPoller $poller,
        private ReconciliationSources $sources,
        private ?Translator $translator = null,
        private ?LoggerInterface $logger = null,
    ) {
    }

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return 'aFina::global.review_reconciliation';
    }

    public function openCount(?\DateTimeInterface $since = null): int
    {
        return !$this->installed() ? 0 : $this->query()->when($since !== null, static fn ($q) => $q->where('v.opened_at', '>=', Carbon::instance($since)))->count();
    }

    public function open(int $page, array $filters = []): array
    {
        if (!$this->installed()) {
            return [];
        }

        $code = $filters['code'] ?? null;

        return array_map($this->item(...), array_values($this->query()->when($code !== null, static fn ($q) => $q->where('v.code', $code))
            ->orderBy('v.opened_at')->orderBy('v.id')->forPage(max(1, $page), self::PAGE_SIZE)->get()->all()));
    }

    /** Only under the id of its present revision, so a page opened before a change, or sent again, decides nothing. */
    public function find(string $id): ?ReviewItem
    {
        $row = $this->row($id);

        return $row === null ? null : $this->item($row);
    }

    public function reviewCase(string $id, bool $personal = false): ?ReviewCase
    {
        $row = $this->row($id, false);

        if ($row === null) {
            return null;
        }

        $record = $this->queries->get((string) $row->uuid);
        $source = $this->sources->get($record->identity->provider);
        $history = array_map(static fn (array $one) => ['event' => $one['event'], 'action' => $one['data']['action'] ?? null, 'actor' => $one['actor'], 'at' => $one['at'], 'revision' => $one['revision'],
            'reason' => $one['reason'], 'evidence' => ($one['data']['evidence'] ?? '') ?: null, 'inputs' => $one['data']['inputs'] ?? []],
            array_slice(array_reverse($this->queries->history($record->id)), 0, self::MAX_HISTORY));

        if ($source === null) {
            return new ReviewCase($this->item($row), history: $history);
        }

        $schema = $source->schema($record->identity->entityType);
        [$sides, $accepted] = $this->queries->snapshots($record->id);
        $hasPersonal = $record->local !== null && array_filter($schema->fields, static fn (FieldSpec $f) => self::hidden($f)) !== [];
        $state = null;

        if ($personal && $hasPersonal) {
            [$sides, $state] = $this->reveal($source, $record, $schema, $sides);
        }

        return new ReviewCase($this->item($row), self::fields($schema, $sides, $accepted), $history, $hasPersonal, $state);
    }

    public function resolve(string $id, string $actor, string $reason): void
    {
        throw new ReviewException('A difference closes by one of its decisions, or once both sides are as agreed.');
    }

    public function dismiss(string $id, string $actor, string $reason): void
    {
        $this->resolve($id, $actor, $reason);
    }

    public function resolveWith(string $id, string $action, string $actor, string $reason): void
    {
        $this->resolveWithInputs($id, $action, $actor, $reason, []);
    }

    public function resolveWithInputs(string $id, string $action, string $actor, string $reason, array $inputs): void
    {
        $row = $this->row($id) ?? throw new ReviewException('The difference is gone, or it changed: open it again.');
        $record = $this->queries->get((string) $row->uuid);
        $source = $this->sources->get($record->identity->provider) ?? throw new ReviewException('The package that compares this is not installed.');

        $offer = $this->offer($source, $record, $row);
        $chosen = $offer?->action($action);

        if (!in_array($action, array_column($this->actions((string) $row->code, $offer), 'key'), true)) {
            throw new ReviewException('This decision does not fit the difference.');
        }

        if ($action === self::RECHECK) {
            $this->reread($record->identity);

            return;
        }

        $revision = (int) $row->revision;

        // What was read some time ago is neither agreed on nor written over.
        if ($chosen?->effect !== CaseAction::NOTE && $this->reread($record->identity)->revision !== $revision) {
            throw new ReviewException('Nothing was decided: it was read again and is not any more as it was shown. Open it again.');
        }

        $evidence = (string) ($inputs['evidence'] ?? '');
        unset($inputs['evidence']);

        try {
            $this->reconciliation->decide($record->id, $revision, $source->schema($record->identity->entityType), $action, $actor, $reason,
                $chosen === null || $chosen->effect === CaseAction::SETTLE, $evidence, $inputs, $chosen === null ? null : $chosen->effect === CaseAction::WRITE);
        } catch (ReconciliationException $e) {
            throw new ReviewException($e->getMessage(), 0, $e);
        }
    }

    /** @throws ReviewException unless both sides were read */
    private function reread(EntityIdentity $identity): ReconciliationRecord
    {
        try {
            $result = $this->poller->recheck($identity);
        } catch (ReconciliationException $e) {
            throw new ReviewException($e->getMessage(), 0, $e);
        }

        return match ($result->outcome) {
            ObserveResult::UNREADABLE => throw new ReviewException('It could not be read now, so nothing was decided; it is tried again later.'),
            ObserveResult::BUSY, ObserveResult::STALE => throw new ReviewException('It is being exported right now; it is read again after that.'),
            default => $result->record,
        };
    }

    /** What the connector adds, only what fits the case; null when it failed to say. */
    private function offer(?ReconciliationSource $source, ReconciliationRecord $record, object $row): ?CaseOffer
    {
        if (!$source instanceof OffersDecisions) {
            return new CaseOffer();
        }

        $findings = ReconciliationQueries::decode($row->findings);

        try {
            return $source->caseOffer(new ReconciliationCase($record, (string) $row->code, array_values($findings['fields'] ?? []), array_values($findings['missing'] ?? []),
                Carbon::parse((string) $row->opened_at)->toDateTimeImmutable()));
        } catch (\Throwable $e) {
            $this->logger?->error('aFina: a package could not say what can be decided about a difference', ['provider' => $record->identity->provider, 'error' => $e::class]);

            return null;
        }
    }

    /** @return list<ReviewAction> */
    private function actions(string $code, ?CaseOffer $offer): array
    {
        $unreadable = $code === Reconciliation::UNREADABLE;
        $unknown = $unreadable || $code === Reconciliation::FIELDS_UNKNOWN;
        $own = array_filter($offer->actions ?? [], static fn (CaseAction $one) => match ($one->effect) {
            CaseAction::SETTLE => !$unknown, // what nobody can compare cannot be agreed on
            CaseAction::WRITE => !$unreadable,
            default => true,
        });

        return [$this->action(self::RECHECK), ...array_map(static fn (CaseAction $one) => $one->action, array_values($own)),
            ...($offer?->accept === true && !$unknown ? [$this->action(Reconciliation::ACCEPT)] : [])];
    }

    private function item(object $row): ReviewItem
    {
        $record = $this->queries->get((string) $row->uuid);
        $findings = ReconciliationQueries::decode($row->findings);
        $source = $this->sources->get($record->identity->provider);
        $code = (string) $row->code;
        $subject = $record->local === null ? "{$record->identity->entityType}:{$record->identity->stableId}" : "{$record->local->entityType}:{$record->local->entityId}";
        $entity = "{$record->identity->provider} {$record->identity->entityType} {$record->identity->stableId}";
        $details = ['external' => $entity, 'organization' => $record->identity->organization, 'environment' => $record->identity->environment, 'failure' => $record->failure,
            'checked_at' => $record->checkedAt, 'decision' => $record->decision === null ? null : "{$record->decision['action']} ({$record->decision['actor']})"];
        $shown = $source === null ? [] : $this->queries->shown($record->id, $source->schema($record->identity->entityType));

        foreach (array_slice($findings['fields'] ?? [], 0, self::MAX_FIELDS) as $key) {
            if (isset($shown[$key])) {
                $details[$key] = $this->text('review_reconciliation_sides', array_map(static fn (?string $v) => $v === null || $v === '' ? '-' : $v, $shown[$key]));
            }
        }

        $offer = $this->offer($source, $record, $row);
        $actions = $source === null ? [] : $this->actions($code, $offer);

        return new ReviewItem(
            "{$row->id}.{$row->revision}",
            $code,
            $subject,
            Carbon::parse((string) $row->opened_at),
            $this->text('review_' . strtolower($code), ['entity' => $entity, 'fields' => implode(', ', $findings['fields'] ?? [])]),
            $this->text('review_' . strtolower($code) . '_remedy'),
            array_filter($details, static fn ($v) => $v !== null && $v !== ''),
            $actions,
            $actions === [] ? ReviewItem::CLOSABLE_ANY : ReviewItem::CLOSABLE_ACTIONS_ONLY,
            $offer->links ?? [],
            $offer?->deadline,
            $offer === null ? $this->text('review_reconciliation_offer_failed') : Remedy::text($offer->consequence),
            $this->pending($record, $offer),
        );
    }

    private function action(string $action): ReviewAction
    {
        $label = 'aFina::global.review_reconciliation_' . $action;

        return $action === self::RECHECK ? new ReviewAction($action, $label) : new ReviewAction($action, $label, $label . '_confirm', inputs: [
            new ReviewActionInput('evidence', 'text', 'aFina::global.review_reconciliation_evidence', help: 'aFina::global.review_reconciliation_evidence_help', maxLength: 500),
        ]);
    }

    /** What was decided and waits, and what the connector says about it. */
    private function pending(ReconciliationRecord $record, ?CaseOffer $offer): string
    {
        $decision = $record->decision;
        $label = $decision === null ? '' : Remedy::text($offer?->action($decision['action'])?->action->label ?? $decision['action']);

        return implode(' ', array_filter([
            $record->writing ? $this->text('review_reconciliation_writing') : '',
            $decision === null ? '' : $this->text('review_reconciliation_' . ($decision['writes'] === false ? 'noted' : 'decided'), ['decision' => $label, 'actor' => $decision['actor'], 'at' => substr($decision['at'], 0, 10)]),
            Remedy::text($offer->pending ?? ''),
        ]));
    }

    /**
     * Reads both sides now for the texts that are stored as fingerprints only. Nothing of it is recorded.
     *
     * @param array<string, Snapshot|null> $sides
     * @return array{0: array<string, Snapshot|null>, 1: string}
     */
    private function reveal(ReconciliationSource $source, ReconciliationRecord $record, EntitySchema $schema, array $sides): array
    {
        try {
            $read = ['local' => $source->readLocal($record->local, $record->identity), 'external' => $source->readExternal($record->identity)];

            if (array_filter($read, static fn (Observation $side) => $side->state === Observation::UNAVAILABLE) !== []) {
                return [$sides, ReviewCase::FAILED];
            }

            $live = array_map(fn (Observation $side) => $this->reconciliation->reveal($schema, $side), $read);
        } catch (\Throwable) {
            return [$sides, ReviewCase::FAILED];
        }

        $changed = false;

        foreach ($live as $side => $now) {
            $changed = $changed || $sides[$side]?->state !== $now->state
                || array_filter($schema->fields, static fn (FieldSpec $f) => Values::equal($f, $now->value($f), $sides[$side]->value($f))[0] === false) !== [];
        }

        return [$live + $sides, $changed ? ReviewCase::CHANGED : ReviewCase::SHOWN];
    }

    private static function hidden(FieldSpec $field): bool
    {
        return ($field->type === FieldSpec::TEXT && !$field->clear) || array_filter($field->columns, self::hidden(...)) !== [];
    }

    /**
     * @param array<string, Snapshot|null> $sides
     * @param list<string> $accepted
     * @return list<array<string, mixed>> those that differ first
     */
    private static function fields(EntitySchema $schema, array $sides, array $accepted): array
    {
        $never = new Snapshot(Observation::UNAVAILABLE);
        $comparison = Comparator::compare($schema, $sides['local'] ?? $never, $sides['external'] ?? $never, $sides['agreed_local'], $sides['agreed_external'], $accepted);
        $out = [];

        foreach ($schema->fields as $key => $field) {
            $values = array_map(static fn (?Snapshot $side) => $side?->value($field), $sides);
            $class = $comparison->fields[$key]->classification ?? $comparison->classification;
            $equal = $comparison->fields[$key]->equal ?? null;
            // An optional value nobody could read is no difference, and not proven to be none.
            $out[] = ['field' => $key, 'status' => $equal === null && $class === Classification::UNCHANGED ? Classification::UNKNOWN : $class, 'differs' => $equal !== true]
                + ($field->type === FieldSpec::ROWS ? RowDiff::of($field, $values) : ['values' => array_map(Values::shown(...), $values)]);
        }

        usort($out, static fn (array $a, array $b) => $b['differs'] <=> $a['differs']);

        return $out;
    }

    /** @param bool $exact false finds the review also when its entity changed since, such as to show it */
    private function row(string $id, bool $exact = true): ?object
    {
        if (preg_match('/^(\d{1,18})(?:\.(\d{1,10}))?$/D', $id, $m) !== 1 || ($exact && !isset($m[2])) || !$this->installed()) {
            return null;
        }

        return $this->query()->where('v.id', (int) $m[1])->when($exact, static fn ($q) => $q->where('r.revision', (int) $m[2]))->first();
    }

    private function query(): Builder
    {
        return DB::table(ReconciliationQueries::REVIEWS . ' as v')->join(ReconciliationQueries::RECORDS . ' as r', 'r.id', '=', 'v.reconciliation_id')->whereNull('v.closed_at')
            ->select(['v.id', 'v.code', 'v.findings', 'v.opened_at', 'r.uuid', 'r.revision']);
    }

    private function installed(): bool
    {
        return DB::connection()->getSchemaBuilder()->hasTable(ReconciliationQueries::REVIEWS);
    }

    /** @param array<string, string> $replace */
    private function text(string $key, array $replace = []): string
    {
        $full = 'aFina::global.' . $key;

        foreach ($this->translator === null ? [] : [null, 'en'] as $locale) {
            $text = $this->translator->get($full, $replace, $locale);

            if (is_string($text) && $text !== $full) {
                return $text;
            }
        }

        return implode(' ', [$key, ...array_values($replace)]);
    }
}
