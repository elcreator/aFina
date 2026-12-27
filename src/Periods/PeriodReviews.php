<?php

namespace Elcreator\aFina\Periods;

use Carbon\Carbon;
use Elcreator\aFina\Documents\DocumentDeadline;
use Elcreator\aFina\Documents\DocumentQueries;
use Elcreator\aFina\Documents\WatchedDeadline;
use Elcreator\aFina\Review\ResolvesWithActionInputs;
use Elcreator\aFina\Review\ResolvesWithNotice;
use Elcreator\aFina\Review\ReviewAction;
use Elcreator\aFina\Review\ReviewActionInput;
use Elcreator\aFina\Review\ReviewDecision;
use Elcreator\aFina\Review\ReviewException;
use Elcreator\aFina\Review\ReviewItem;
use Elcreator\aFina\Review\ReviewNotice;
use Illuminate\Contracts\Translation\Translator;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Elcreator\aFina\Support\RowTimes;

/**
 * Review source `periods`: postings that wait because a date is missing or their period is locked, refused or
 * unknown. Every case closes by a named decision with its evidence only. The id is the review's own row: when the
 * facts change, the review is replaced and a late decision closes nothing.
 */
final class PeriodReviews implements ResolvesWithActionInputs, ResolvesWithNotice
{
    public const KEY = 'periods';

    /** The period takes the original day after all, as a person made sure in the accounting system. */
    public const POST_ORIGINAL = 'post_original';
    /** Post it as an adjustment on a later day; the source's dates stay. */
    public const POST_ADJUSTMENT = 'post_adjustment';
    /** The accountant entered it in the accounting system: link that entry and post nothing. */
    public const LINK_EXTERNAL = 'link_external';

    /** More would push the facts out of the 20 details ReviewItem::toArray() keeps. */
    private const MAX_DEADLINES = 4;

    public function __construct(private PeriodRegistry $registry, private PeriodQueries $queries, private DocumentQueries $documents, private ?Translator $translator = null)
    {
    }

    /**
     * The correction routes of a review. A lock the accounting system reported is lifted there and not by a decision here.
     *
     * @return list<string>
     */
    public static function actionsOf(string $code, bool $adjustable): array
    {
        $adjust = $adjustable ? [self::POST_ADJUSTMENT] : [];

        return match ($code) {
            PeriodRegistry::DATE_MISSING => [self::LINK_EXTERNAL],
            PeriodRegistry::LOCKED => [...$adjust, self::LINK_EXTERNAL],
            default => [self::POST_ORIGINAL, ...$adjust, self::LINK_EXTERNAL],
        };
    }

    /** Whether an agent may not take this action: posting into the original period, and anything once a person undid an agent's decision on the posting. */
    public static function peopleOnly(string $action, bool $undone): bool
    {
        return $undone || $action === self::POST_ORIGINAL;
    }

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return 'aFina::global.review_periods';
    }

    public function openCount(?\DateTimeInterface $since = null): int
    {
        return !$this->installed() ? 0 : $this->query()->when($since !== null, static fn ($q) => RowTimes::since($q, PeriodQueries::REVIEWS, 'r.opened_at', $since))->count();
    }

    public function open(int $page, array $filters = []): array
    {
        if (!$this->installed()) {
            return [];
        }

        $code = $filters['code'] ?? null;
        $rows = $this->query()->when($code !== null, static fn ($q) => $q->where('r.code', $code))->orderBy('r.opened_at')->orderBy('r.id')
            ->forPage(max(1, $page), self::PAGE_SIZE)->get()->all();

        return array_map($this->item(...), $rows);
    }

    public function find(string $id): ?ReviewItem
    {
        $row = ctype_digit($id) && strlen($id) < 19 && $this->installed() ? $this->query()->where('r.id', (int) $id)->first() : null;

        return $row === null ? null : $this->item($row);
    }

    public function resolve(string $id, string $actor, string $reason): void
    {
        throw new ReviewException('A period review closes with one of its decisions only.');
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
        $this->resolveWithNotice(new ReviewDecision($id, $action, $actor, $reason, $inputs));
    }

    /** Tells an agent that a person can undo its decision, and until when nothing is sent. */
    public function resolveWithNotice(ReviewDecision $decision): ?ReviewNotice
    {
        if (!ctype_digit($decision->id) || strlen($decision->id) > 18) {
            throw new ReviewException('The period review is unknown.');
        }

        $posting = $this->registry->decide((int) $decision->id, $decision->action, $decision->actor, $decision->reason, $decision->inputs);

        return $posting->agentDecision === null ? null : new ReviewNotice(ReviewNotice::INFO, $posting->heldUntil === null
            ? $this->text('review_agent_listed') : $this->text('review_agent_held', ['until' => AgentDecisions::shown($posting->heldUntil)]));
    }

    private function installed(): bool
    {
        return DB::connection()->getSchemaBuilder()->hasTable(PeriodQueries::REVIEWS);
    }

    private function query(): Builder
    {
        return DB::table(PeriodQueries::REVIEWS . ' as r')->join(PeriodQueries::POSTINGS . ' as p', 'p.id', '=', 'r.posting_id')->whereNull('r.closed_at')
            ->select(['r.id', 'r.code', 'r.findings', 'r.opened_at', 'p.uuid',
                ...(DB::connection()->getSchemaBuilder()->hasColumn(PeriodQueries::REVIEWS, 'opened_ts') ? ['r.opened_ts'] : [])]);
    }

    private function item(object $row): ReviewItem
    {
        $posting = $this->queries->find((string) $row->uuid);
        $code = (string) $row->code;
        $findings = PeriodQueries::decode($row->findings);
        $ledger = $posting->ledger;
        // Deadlines first: waiting for a person does not move them.
        $details = $this->deadlines($posting) + $findings;

        foreach ($posting->dates->toArray() as $kind => $date) {
            $details += [($kind === AccountingDates::POSTING ? 'original_posting_date' : "{$kind}_date") => "{$date['date']} ({$date['source']})"];
        }

        $details += ['event' => "{$ledger->provider} {$posting->eventKey}", 'ledger' => trim("{$ledger->entity} {$ledger->ledger}"), 'period' => $posting->period->state,
            'checked_at' => $posting->period->checkedAt, 'document' => $posting->documentId, 'environment' => $ledger->environment, 'posting' => $posting->id, 'purpose' => $posting->purpose];
        $order = $posting->orders[0] ?? null;

        return new ReviewItem(
            (string) $row->id,
            $code,
            $order === null ? "posting:{$posting->id}" : "{$order->entityType}:{$order->entityId}",
            RowTimes::told($row, 'opened_at'),
            $this->text('review_' . strtolower($code), ['event' => $posting->eventKey, 'date' => $posting->postingDate->date ?? '-', 'missing' => (string) ($findings['missing'] ?? '')]),
            $this->text('review_' . strtolower($code) . '_remedy'),
            array_filter($details, static fn ($v) => $v !== null && $v !== ''),
            array_map(fn (string $action) => $this->action($action, self::peopleOnly($action, $posting->undone)), self::actionsOf($code, $posting->adjustable)),
            ReviewItem::CLOSABLE_ACTIONS_ONLY,
        );
    }

    /** @return array<string, string> the plan's deadlines and those still watched on the document, the first due first */
    private function deadlines(PostingRecord $posting): array
    {
        $watched = $posting->documentId === null ? [] : array_filter($this->documents->deadlines($posting->documentId),
            static fn (WatchedDeadline $w) => in_array($w->state, WatchedDeadline::WATCHED, true));
        $all = [...$posting->deadlines, ...array_map(static fn (WatchedDeadline $w) => $w->deadline, array_values($watched))];
        usort($all, static fn (DocumentDeadline $a, DocumentDeadline $b) => $a->dueAt() <=> $b->dueAt());
        $out = [];

        foreach ($all as $deadline) {
            if (count($out) < self::MAX_DEADLINES) {
                $out += ["deadline_{$deadline->kind}" => "{$deadline->due} {$deadline->timeZone}" . ($deadline->basis === null ? '' : " ({$deadline->basis})")
                    . ($deadline->dueAt()->lessThanOrEqualTo(Carbon::now()) ? ' - ' . $this->text('review_periods_overdue') : '')];
            }
        }

        return $out;
    }

    private function action(string $action, bool $peopleOnly): ReviewAction
    {
        $label = static fn (string $key): string => 'aFina::global.review_periods_' . $key;
        $evidence = new ReviewActionInput('evidence', 'text', $label('input_evidence'), true, help: $label('input_evidence_help'), maxLength: 500);

        return new ReviewAction($action, $label($action), $label($action . '_confirm'), inputs: match ($action) {
            self::POST_ORIGINAL => [$evidence],
            self::POST_ADJUSTMENT => [new ReviewActionInput('date', 'date', $label('input_date'), true, help: $label('input_date_help')), $evidence],
            default => [
                new ReviewActionInput('reference', 'text', $label('input_reference'), true, help: $label('input_reference_help'), maxLength: 191),
                new ReviewActionInput('date', 'date', $label('input_external_date')),
            ],
        }, peopleOnly: $peopleOnly);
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
