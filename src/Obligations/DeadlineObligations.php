<?php

namespace Elcreator\aFina\Obligations;

use Carbon\Carbon;
use Elcreator\aFina\Documents\DeadlineStore;
use Elcreator\aFina\Documents\WatchedDeadline;
use Elcreator\aFina\Events\Timestamp;
use Elcreator\aFina\Review\ReviewLink;
use Illuminate\Database\Connection as DbConnection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The deadlines packages recorded on documents (`afina_document_deadlines`), read by the clock and not by the stored
 * state, so a list is right before the watcher ran. A deadline is `due` until the end of its last day in its own time
 * zone and `overdue` after it. A fulfilled one is `verified` (a status the package reported met it); a waived one is
 * `manually_fulfilled` (a manager set it aside with a reason, which stays on the Documents tab). One a package marked as
 * no longer applying is no duty any more and is not listed.
 */
final class DeadlineObligations implements ObligationSource
{
    public const KEY = 'deadlines';

    private const REF = '/^([0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}):([a-z][a-z0-9_]{1,31}):(\d{4}-\d\d-\d\d)$/D';

    public function __construct(private ?string $connection = null)
    {
    }

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return 'aFina::global.obligation_source_deadlines';
    }

    public function filters(): array
    {
        return ['entity', 'connection', 'environment', 'order', 'period', 'code'];
    }

    public function counts(ObligationScope $scope): array
    {
        if (!$this->installed()) {
            return [];
        }

        $counts = [];

        foreach (ObligationState::ALL as $state) {
            $n = $this->narrow($this->base($scope), $scope, [$state])->count();
            $n > 0 && $counts[$state] = $n;
        }

        return $counts;
    }

    public function page(ObligationScope $scope, int $page): ObligationPage
    {
        if (!$this->installed()) {
            return new ObligationPage([]);
        }

        $size = self::PAGE_SIZE;
        $rows = $this->narrow($this->base($scope), $scope, $scope->states())->orderBy('d.due_at')->orderBy('d.id')
            ->offset((max(1, $page) - 1) * $size)->limit($size + 1)->get($this->columns())->all();
        $more = count($rows) > $size;

        return new ObligationPage($this->items(array_slice($rows, 0, $size), $scope), $more);
    }

    public function find(string $ref, ObligationScope $scope): ?Obligation
    {
        if (!$this->installed() || preg_match(self::REF, $ref, $m) !== 1) {
            return null;
        }

        $row = $this->base(new ObligationScope(now: $scope->now))->where('doc.uuid', $m[1])->where('d.kind', $m[2])->where('d.due', $m[3])->first($this->columns());

        return $row === null ? null : $this->items([$row], $scope)[0];
    }

    /** @return list<string> */
    private function columns(): array
    {
        return ['d.id', 'd.document_id', 'd.kind', 'd.due', 'd.time_zone', 'd.basis', 'd.due_at', 'd.state', 'd.fulfilled_at', 'd.evidence', 'd.waived_at',
            'doc.uuid', 'doc.provider', 'doc.connection_id', 'doc.environment', 'doc.issuer_id', 'doc.number', 'doc.total_minor', 'doc.currency'];
    }

    /** A query of deadlines still duties, with the filters but not the state. */
    private function base(ObligationScope $scope): Builder
    {
        $query = $this->db()->table(DeadlineStore::TABLE . ' as d')->join('afina_documents as doc', 'doc.id', '=', 'd.document_id')
            ->where('d.state', '!=', WatchedDeadline::NOT_APPLICABLE);

        foreach (['entity' => 'doc.issuer_id', 'connection' => 'doc.connection_id', 'environment' => 'doc.environment', 'code' => 'd.kind'] as $name => $column) {
            if (($value = $scope->filter($name)) !== null) {
                $query->where($column, $value);
            }
        }

        if (($order = $scope->filter('order')) !== null) {
            $query->whereIn('doc.id', $this->db()->table('afina_document_links')->where('type', 'order')->where('target_id', $order)->select('document_id'));
        }

        if (($period = $scope->filter('period')) !== null) {
            $first = Carbon::createFromFormat('!Y-m', $period, 'UTC');
            $query->where('d.due', '>=', $first->format('Y-m-d'))->where('d.due', '<=', $first->endOfMonth()->format('Y-m-d'));
        }

        return $query;
    }

    /** @param list<string> $states */
    private function narrow(Builder $query, ObligationScope $scope, array $states): Builder
    {
        $at = DeadlineStore::column($scope->now);
        $open = [WatchedDeadline::OPEN, WatchedDeadline::WARNED];

        return $query->where(static function (Builder $q) use ($states, $at, $open) {
            $q->whereRaw('1 = 0');

            foreach ($states as $state) {
                match ($state) {
                    ObligationState::DUE => $q->orWhere(static fn (Builder $x) => $x->whereIn('d.state', $open)->where('d.due_at', '>', $at)),
                    ObligationState::OVERDUE => $q->orWhere(static fn (Builder $x) => $x->whereIn('d.state', WatchedDeadline::WATCHED)->where('d.due_at', '<=', $at)),
                    ObligationState::VERIFIED => $q->orWhere('d.state', WatchedDeadline::FULFILLED),
                    ObligationState::MANUALLY_FULFILLED => $q->orWhere('d.state', WatchedDeadline::WAIVED),
                    default => null,
                };
            }
        });
    }

    /**
     * @param list<object> $rows
     * @return list<Obligation>
     */
    private function items(array $rows, ObligationScope $scope): array
    {
        $ids = array_map(static fn (object $r) => (int) $r->document_id, $rows);
        $orders = [];
        $checked = [];

        if ($ids !== []) {
            foreach ($this->db()->table('afina_document_links')->where('type', 'order')->whereIn('document_id', $ids)->orderBy('id')->get(['document_id', 'target_id']) as $link) {
                $orders[(int) $link->document_id][] = (string) $link->target_id;
            }

            // When the issuing package last reported on the document: the last time anyone looked at its duties.
            foreach ($this->db()->table('afina_document_statuses')->where('applied', true)->whereIn('document_id', $ids)->groupBy('document_id')
                ->selectRaw('document_id, max(status_at) as last_at')->get() as $seen) {
                $checked[(int) $seen->document_id] = DeadlineStore::time($seen->last_at);
            }
        }

        return array_map(function (object $r) use ($scope, $orders, $checked) {
            $due = DeadlineStore::column($r->due_at);
            $state = match ((string) $r->state) {
                WatchedDeadline::FULFILLED => ObligationState::VERIFIED,
                WatchedDeadline::WAIVED => ObligationState::MANUALLY_FULFILLED,
                default => $due <= DeadlineStore::column($scope->now) ? ObligationState::OVERDUE : ObligationState::DUE,
            };
            $linked = $orders[(int) $r->document_id] ?? [];
            $order = $linked[0] ?? null;
            $links = [new ReviewLink('aFina::global.obligation_link_document', '?tab=documents' . ((string) $r->number !== '' ? '&number=' . rawurlencode((string) $r->number)
                : ($order !== null ? '&order=' . rawurlencode($order) : '')))];

            return new Obligation(
                source: self::KEY,
                ref: $r->uuid . ':' . $r->kind . ':' . $r->due,
                kind: (string) $r->kind,
                title: 'aFina::global.obligation_deadline',
                state: $state,
                origin: (string) ($r->basis ?? ''),
                titleParams: ['kind' => (string) $r->kind, 'number' => (string) ($r->number ?? '')],
                legalEntity: $r->issuer_id === null ? null : (string) $r->issuer_id,
                connectionId: (string) $r->connection_id === '' ? null : (string) $r->connection_id,
                provider: (string) $r->provider,
                environment: (string) $r->environment,
                order: $order,
                orders: $linked,
                period: substr((string) $r->due, 0, 7),
                dueDate: (string) $r->due,
                dueAt: DeadlineStore::time($r->due_at),
                lastCheckedAt: $checked[(int) $r->document_id] ?? null,
                links: $links,
                remedy: $state === ObligationState::OVERDUE || $state === ObligationState::DUE ? 'aFina::global.obligation_remedy_deadline' : '',
                amountMinor: $scope->amounts && $r->total_minor !== null ? (int) $r->total_minor : null,
                currency: $scope->amounts && $r->total_minor !== null ? (string) $r->currency : null,
                details: ['time_zone' => (string) $r->time_zone, 'fulfilled_at' => DeadlineStore::time($r->fulfilled_at), 'waived_at' => Timestamp::fromLocal($r->waived_at)],
                evidence: $r->evidence === null ? null : (string) $r->evidence,
            );
        }, $rows);
    }

    private function installed(): bool
    {
        return DeadlineStore::installed($this->db()) && $this->db()->getSchemaBuilder()->hasTable('afina_documents');
    }

    private function db(): DbConnection
    {
        return DB::connection($this->connection);
    }
}
