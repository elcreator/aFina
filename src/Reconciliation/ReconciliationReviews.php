<?php

namespace Elcreator\aFina\Reconciliation;

use Carbon\Carbon;
use Elcreator\aFina\Review\ResolvesWithActionInputs;
use Elcreator\aFina\Review\ReviewAction;
use Elcreator\aFina\Review\ReviewActionInput;
use Elcreator\aFina\Review\ReviewException;
use Elcreator\aFina\Review\ReviewItem;
use Illuminate\Contracts\Translation\Translator;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Review source `reconciliation`: the differences a person has to look at. A case closes by itself once a reading
 * finds both sides as agreed, or by accepting the pair as it is; neither writes anything to the service. The id is the
 * review's own row: when the difference changes, the case is replaced and a late decision closes nothing.
 */
final class ReconciliationReviews implements ResolvesWithActionInputs
{
    public const KEY = 'reconciliation';

    /** Read both sides again now. */
    public const RECHECK = 'recheck';

    private const MAX_FIELDS = 12;

    public function __construct(
        private Reconciliation $reconciliation,
        private ReconciliationQueries $queries,
        private ReconciliationPoller $poller,
        private ReconciliationSources $sources,
        private ?Translator $translator = null,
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

    public function find(string $id): ?ReviewItem
    {
        $row = $this->row($id);

        return $row === null ? null : $this->item($row);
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

        if (!in_array($action, $this->actions((string) $row->code, true), true)) {
            throw new ReviewException('This decision does not fit the difference.');
        }

        if ($action === self::RECHECK) {
            try {
                $outcome = $this->poller->recheck($record->identity)->outcome;
            } catch (ReconciliationException $e) {
                throw new ReviewException($e->getMessage(), 0, $e);
            }

            if ($outcome === ObserveResult::UNREADABLE) {
                throw new ReviewException('It could not be read now; it is tried again later.');
            }

            if (in_array($outcome, [ObserveResult::BUSY, ObserveResult::STALE], true)) {
                throw new ReviewException('It is being exported right now; it is read again after that.');
            }

            return;
        }

        try {
            // The revision belongs to the case just found: what changed in between refuses the decision.
            $this->reconciliation->decide($record->id, (int) $row->revision, $source->schema($record->identity->entityType), Reconciliation::ACCEPT, $actor, $reason, true, (string) ($inputs['evidence'] ?? ''));
        } catch (ReconciliationException $e) {
            throw new ReviewException($e->getMessage(), 0, $e);
        }
    }

    /** @return list<string> */
    private function actions(string $code, bool $installed): array
    {
        return match (true) {
            !$installed => [],
            in_array($code, [Reconciliation::UNREADABLE, Reconciliation::FIELDS_UNKNOWN], true) => [self::RECHECK],
            default => [self::RECHECK, Reconciliation::ACCEPT],
        };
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

        $actions = $this->actions($code, $source !== null);

        return new ReviewItem(
            (string) $row->id,
            $code,
            $subject,
            Carbon::parse((string) $row->opened_at),
            $this->text('review_' . strtolower($code), ['entity' => $entity, 'fields' => implode(', ', $findings['fields'] ?? [])]),
            $this->text('review_' . strtolower($code) . '_remedy'),
            array_filter($details, static fn ($v) => $v !== null && $v !== ''),
            array_map($this->action(...), $actions),
            $actions === [] ? ReviewItem::CLOSABLE_ANY : ReviewItem::CLOSABLE_ACTIONS_ONLY,
        );
    }

    private function action(string $action): ReviewAction
    {
        $label = 'aFina::global.review_reconciliation_' . $action;

        return $action === self::RECHECK ? new ReviewAction($action, $label) : new ReviewAction($action, $label, $label . '_confirm', inputs: [
            new ReviewActionInput('evidence', 'text', 'aFina::global.review_reconciliation_evidence', help: 'aFina::global.review_reconciliation_evidence_help', maxLength: 500),
        ]);
    }

    private function row(string $id): ?object
    {
        return ctype_digit($id) && strlen($id) < 19 && $this->installed() ? $this->query()->where('v.id', (int) $id)->first() : null;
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
