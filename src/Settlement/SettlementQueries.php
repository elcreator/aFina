<?php

namespace Elcreator\aFina\Settlement;

use Illuminate\Database\Connection as DbConnection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** Reads recorded settlements. */
final class SettlementQueries
{
    public const ENTRIES = 'afina_settlement_entries';
    public const REVISIONS = 'afina_settlement_revisions';
    public const SIGHTINGS = 'afina_settlement_sightings';
    public const PERIODS = 'afina_settlement_periods';
    public const IMPORTS = 'afina_settlement_imports';
    public const REVIEWS = 'afina_settlement_reviews';

    public const PAGE_SIZE = 200;

    public function __construct(private SettlementReconciler $reconciler = new SettlementReconciler(), private ?string $connection = null)
    {
    }

    /** The period with exactly these bounds; null when it was never read. */
    public function statement(SettlementRequest $request): ?SettlementStatement
    {
        $row = $this->db()->table(self::PERIODS)->where($request->scope->toArray())->where('period_from', $request->from)->where('period_to', $request->to)->first();

        return $row === null ? null : $this->reconciler->statement($this->db(), $row);
    }

    /** @return list<SettlementStatement> the newest periods of an account first */
    public function statements(SettlementScope $scope, int $limit = 12): array
    {
        return array_values(array_map(fn (object $row) => $this->reconciler->statement($this->db(), $row),
            $this->db()->table(self::PERIODS)->where($scope->toArray())->orderByDesc('period_to')->orderByDesc('period_from')->limit(max(1, $limit))->get()->all()));
    }

    /** A movement by the provider's id, as it is in effect; a withdrawn one says so by its origin. */
    public function find(SettlementScope $scope, string $sourceId): ?SettlementRecord
    {
        return $this->records($scope, static fn (Builder $q) => $q->where('e.source_id', $sourceId))[0] ?? null;
    }

    /**
     * @param list<string> $sourceIds
     * @return list<SettlementRecord> those of them that are recorded, as they are in effect
     * @internal for SettlementReviews
     */
    public function named(SettlementScope $scope, array $sourceIds): array
    {
        return $sourceIds === [] ? [] : $this->records($scope, static fn (Builder $q) => $q->whereIn('e.source_id', $sourceIds)->orderBy('e.posted_at')->orderBy('e.id'));
    }

    /** @return list<SettlementRecord> a page of the movements posted in a period, oldest first, withdrawn ones included */
    public function movements(SettlementRequest $request, int $page = 1): array
    {
        return $this->records($request->scope, static fn (Builder $q) => $q->where('e.posted_at', '>=', $request->from)->where('e.posted_at', '<', $request->to)
            ->orderBy('e.posted_at')->orderBy('e.id')->forPage(max(1, $page), self::PAGE_SIZE));
    }

    /** @return list<SettlementRecord> the payout itself and what it is known to have carried */
    public function payout(SettlementScope $scope, string $payoutId): array
    {
        // '' stands for "no payout yet".
        return $payoutId === '' ? [] : $this->records($scope, static fn (Builder $q) => $q->where('e.payout_id', $payoutId)->orderBy('e.posted_at')->orderBy('e.id'));
    }

    /** @return list<SettlementRecord> what took a movement back, such as the won dispute or the parts of a released reserve */
    public function reversals(SettlementScope $scope, string $sourceId): array
    {
        return $this->records($scope, static fn (Builder $q) => $q->where('e.reverses', $sourceId)->orderBy('e.posted_at')->orderBy('e.id'));
    }

    /** @return list<SettlementRecord> every revision of a movement, oldest first: replaced and late ones too */
    public function history(SettlementScope $scope, string $sourceId): array
    {
        return $this->records($scope, static fn (Builder $q) => $q->where('e.source_id', $sourceId)->orderBy('r.revision'), false);
    }

    /**
     * @param \Closure(Builder): mixed $narrow
     * @return list<SettlementRecord>
     */
    private function records(SettlementScope $scope, \Closure $narrow, bool $current = true): array
    {
        $query = $this->db()->table(self::ENTRIES . ' as e')->select(['e.uuid', 'e.source_id', 'r.data', 'r.revision', 'r.origin', 'r.as_of', 'r.actor', 'r.reason'])
            ->join(self::REVISIONS . ' as r', static function ($join) use ($current) {
                $join->on('r.entry_id', '=', 'e.id');

                if ($current) {
                    $join->on('r.revision', '=', 'e.current_revision');
                }
            });

        foreach ($scope->toArray() as $column => $value) {
            $query->where("e.{$column}", $value);
        }

        $narrow($query);

        return array_values(array_map(static fn (object $row) => new SettlementRecord((string) $row->uuid, $scope,
            SettlementEntry::fromContent((string) $row->source_id, self::decode($row->data)), (int) $row->revision, (string) $row->origin, (string) $row->as_of, $row->actor, $row->reason),
            $query->get()->all()));
    }

    /**
     * @return array<array-key, mixed>
     * @internal
     */
    public static function decode(?string $json): array
    {
        return $json === null ? [] : json_decode($json, true, 16, JSON_THROW_ON_ERROR);
    }

    private function db(): DbConnection
    {
        return DB::connection($this->connection);
    }
}
