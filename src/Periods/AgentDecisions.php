<?php

namespace Elcreator\aFina\Periods;

use Carbon\Carbon;
use Elcreator\aFina\Review\ResolvesWithNotice;
use Elcreator\aFina\Review\ReviewAction;
use Elcreator\aFina\Review\ReviewDecision;
use Elcreator\aFina\Review\ReviewException;
use Elcreator\aFina\Review\ReviewItem;
use Elcreator\aFina\Review\ReviewNotice;
use Elcreator\aFina\Security\Permissions;
use Elcreator\aFina\Support\SiteDay;
use Illuminate\Contracts\Translation\Translator;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Elcreator\aFina\Support\EventTime;
use Elcreator\aFina\Support\RowTimes;

/**
 * Review source `agent_decisions`: adjustments and linked entries that an agent decided about a posting. Each stays
 * until a person confirms or undoes it, also when it was sent meanwhile or another decision followed.
 */
final class AgentDecisions implements ResolvesWithNotice
{
    public const KEY = 'agent_decisions';

    /** A person agrees. An adjustment that is still held is released, which needs Permissions::RELEASE as well. */
    public const CONFIRM = 'confirm';
    /** The posting waits for a decision again. Only while no entry of ours can exist. */
    public const UNDO = 'undo';

    public const ADJUSTMENT = 'AGENT_ADJUSTMENT';
    public const LINK = 'AGENT_LINKED_ENTRY';

    /** Where a decision stands: held before sending, not sent yet, on its way, posted, the linked entry stands, or not in effect. */
    public const HELD = 'held';
    public const PENDING = 'pending';
    public const SENDING = 'sending';
    public const POSTED = 'posted';
    public const LINKED = 'linked';
    public const REPLACED = 'replaced';

    /** The states in which it can be undone. */
    public const UNDOABLE = [self::HELD, self::PENDING, self::LINKED];

    private const CODES = [self::ADJUSTMENT => PeriodReviews::POST_ADJUSTMENT, self::LINK => PeriodReviews::LINK_EXTERNAL];

    public function __construct(private PeriodRegistry $registry, private PeriodQueries $queries, private ?Translator $translator = null)
    {
    }

    /** @internal where the decision of this id stands, by the row of its posting */
    public static function stateOf(int $id, object $posting): string
    {
        return match (true) {
            (int) $posting->decision_id !== $id => self::REPLACED,
            $posting->status === PostingRecord::SENDING => self::SENDING,
            $posting->status === PostingRecord::POSTED => self::POSTED,
            $posting->status === PostingRecord::EXTERNAL => self::LINKED,
            PeriodQueries::held($posting) => self::HELD,
            default => self::PENDING,
        };
    }

    /** @internal the end of a hold as people read it, in the website's time zone */
    public static function shown(string $until): string
    {
        return Carbon::parse($until)->setTimezone(SiteDay::zone())->format('Y-m-d H:i T');
    }

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return 'aFina::global.review_agent_decisions';
    }

    public function openCount(?\DateTimeInterface $since = null): int
    {
        return !$this->installed() ? 0 : $this->query()->when($since !== null, static fn ($q) => RowTimes::since($q, PeriodQueries::DECISIONS, 'd.decided_at', $since))->count();
    }

    public function open(int $page, array $filters = []): array
    {
        $code = $filters['code'] ?? null;

        if (!$this->installed() || ($code !== null && !isset(self::CODES[$code]))) {
            return [];
        }

        $rows = $this->query()->when($code !== null, static fn ($q) => $q->where('d.action', self::CODES[$code]))->orderBy('d.decided_at')->orderBy('d.id')
            ->forPage(max(1, $page), self::PAGE_SIZE)->get()->all();

        return array_map($this->item(...), $rows);
    }

    public function find(string $id): ?ReviewItem
    {
        $row = ctype_digit($id) && strlen($id) < 19 && $this->installed() ? $this->query()->where('d.id', (int) $id)->first() : null;

        return $row === null ? null : $this->item($row);
    }

    public function resolve(string $id, string $actor, string $reason): void
    {
        throw new ReviewException('What an agent decided is confirmed or undone only.');
    }

    public function dismiss(string $id, string $actor, string $reason): void
    {
        $this->resolve($id, $actor, $reason);
    }

    public function resolveWith(string $id, string $action, string $actor, string $reason): void
    {
        $this->resolveWithNotice(new ReviewDecision($id, $action, $actor, $reason));
    }

    public function resolveWithNotice(ReviewDecision $decision): ?ReviewNotice
    {
        if (!ctype_digit($decision->id) || strlen($decision->id) > 18 || !$this->installed()) {
            throw new ReviewException('The decision is unknown.');
        }

        $decided = $this->registry->settle((int) $decision->id, $decision->action, $decision->actor, $decision->reason);

        return match (true) {
            $decision->action !== self::UNDO => null,
            // The delivery that found the link has ended, so no wake reaches it.
            $decided === PeriodReviews::LINK_EXTERNAL => new ReviewNotice(ReviewNotice::WARNING, $this->text('undone_link')),
            default => new ReviewNotice(ReviewNotice::INFO, $this->text('undone_adjustment')),
        };
    }

    private function installed(): bool
    {
        return DB::connection()->getSchemaBuilder()->hasColumn(PeriodQueries::POSTINGS, 'decision_id');
    }

    private function query(): Builder
    {
        return DB::table(PeriodQueries::DECISIONS . ' as d')->join(PeriodQueries::POSTINGS . ' as p', 'p.id', '=', 'd.posting_id')->whereNull('d.closed_at')
            // d.*: the columns of the e-mail notice come with a later migration
            ->select(['d.*', 'p.uuid', 'p.decision_id', 'p.status', 'p.held_until', 'p.reference as posted_reference']);
    }

    private function item(object $row): ReviewItem
    {
        $posting = $this->queries->find((string) $row->uuid);
        $state = self::stateOf((int) $row->id, $row);
        $link = $row->action === PeriodReviews::LINK_EXTERNAL;
        $date = PeriodQueries::decode($row->route_date)['date'] ?? null;
        $until = $state === self::HELD ? self::shown((string) $row->held_until) : null;
        $order = $posting->orders[0] ?? null;
        $ledger = $posting->ledger;
        $details = [
            'agent' => $row->actor, 'reason' => $row->reason, 'evidence' => $row->evidence, ($link ? 'linked_entry' : 'adjustment_date') => $link ? $row->reference : $date,
            'entry_date' => $link ? $date : null, 'held_until' => $until, 'posted_entry' => $state === self::POSTED ? $row->posted_reference : null, 'notice_mail' => $row->notice_state ?? null,
            'original_posting_date' => $posting->dates->posting?->date, 'review' => $row->code,
            'event' => "{$ledger->provider} {$posting->eventKey}", 'ledger' => trim("{$ledger->entity} {$ledger->ledger}"), 'environment' => $ledger->environment,
            'document' => $posting->documentId, 'posting' => $posting->id, 'zone' => $row->day_zone ?? null,
        ];

        return new ReviewItem(
            (string) $row->id,
            $link ? self::LINK : self::ADJUSTMENT,
            $order === null ? "posting:{$posting->id}" : "{$order->entityType}:{$order->entityId}",
            RowTimes::told($row, 'decided_at', EventTime::zoneOf($row)),
            $this->text($link ? 'linked_title' : 'adjusted_title', ['event' => $posting->eventKey, 'reference' => (string) $row->reference, 'date' => (string) $date]),
            $this->text('state_' . $state),
            array_filter($details, static fn ($v) => $v !== null && $v !== ''),
            $this->actions($state),
            ReviewItem::CLOSABLE_ACTIONS_ONLY,
            consequence: $until === null ? '' : $this->text('held_consequence', ['until' => $until]),
            written: ['reason', 'evidence'],
        );
    }

    /** @return list<ReviewAction> */
    private function actions(string $state): array
    {
        $key = 'aFina::global.review_agent_';
        $confirm = $state === self::HELD ? 'release' : 'confirm';

        return [
            new ReviewAction(self::CONFIRM, $key . $confirm, $key . $confirm . '_confirm', permission: $state === self::HELD ? Permissions::RELEASE : null, peopleOnly: true),
            ...(in_array($state, self::UNDOABLE, true) ? [new ReviewAction(self::UNDO, $key . 'undo', $key . 'undo_confirm', peopleOnly: true)] : []),
        ];
    }

    /** @param array<string, string> $replace */
    private function text(string $key, array $replace = []): string
    {
        $full = 'aFina::global.review_agent_' . $key;

        foreach ($this->translator === null ? [] : [null, 'en'] as $locale) {
            $text = $this->translator->get($full, $replace, $locale);

            if (is_string($text) && $text !== $full) {
                return $text;
            }
        }

        return implode(' ', [$key, ...array_values($replace)]);
    }
}
