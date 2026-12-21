<?php

namespace Elcreator\aFina\ServicePeriods;

use Carbon\Carbon;
use Elcreator\aFina\Delivery\Subject;
use Elcreator\aFina\Documents\DocumentDates;
use Elcreator\aFina\Events\Timestamp;
use Illuminate\Database\Connection as DbConnection;
use Illuminate\Support\Facades\DB;

/** Read-only views of the recorded service periods for connectors and exports. Nothing before the migration ran. */
final class ServicePeriodQueries
{
    public const TABLE = 'afina_service_periods';

    public function __construct(private ?string $connection = null)
    {
    }

    /** @param string $key ServicePeriod::key() */
    public function find(string $environment, string $key, string $connectionId = ''): ?ServicePeriodRecord
    {
        $ref = ServicePeriod::ref($key);

        return $ref === null ? null : $this->records(static fn ($q) => $q->where('environment', $environment)->where('connection_id', $connectionId)
            ->where('source', $ref[0])->where('period_id', $ref[1]))[0] ?? null;
    }

    /**
     * What an order sold, ended or credited, oldest first. Without a shop the order is the record of the paid period,
     * `subscriptions:subscription_period:<id>`, as the payment allocation names it.
     *
     * @return list<ServicePeriodRecord>
     */
    public function forOrder(string $environment, Subject $order): array
    {
        return $this->records(static fn ($q) => $q->where('environment', $environment)->where('order_local_id', $order->entityId)
            ->where('commerce_source', $order->source)->where('order_local_type', $order->entityType));
    }

    /**
     * @param string $source the system that gave the subscription id
     * @return list<ServicePeriodRecord> oldest first
     */
    public function forSubscription(string $environment, string $source, string $subscriptionId, string $connectionId = ''): array
    {
        return $this->records(static fn ($q) => $q->where('environment', $environment)->where('connection_id', $connectionId)
            ->where('source', $source)->where('subscription_id', $subscriptionId));
    }

    /** The period with everything recorded against it, whatever order or document that came with. */
    public function history(string $environment, string $key, string $connectionId = ''): ServicePeriodHistory
    {
        $ref = ServicePeriod::ref($key);

        return new ServicePeriodHistory($key, $this->find($environment, $key, $connectionId), $ref === null ? [] : $this->records(
            static fn ($q) => $q->where('environment', $environment)->where('connection_id', $connectionId)
                ->where('original_source', $ref[0])->where('original_id', $ref[1])));
    }

    /**
     * Every entry whose service may fall between two days, the first and the last included, and the changes of those.
     * Days count in the time zone of the source. An entry with an unknown or open end, or an unknown start, is there
     * as well: nobody can say that it does not belong.
     *
     * @param string|null $from Y-m-d; null: from the beginning
     * @param string|null $to Y-m-d; null: without an end
     * @return \Generator<int, ServicePeriodRecord> oldest first
     */
    public function between(string $environment, ?string $from = null, ?string $to = null): \Generator
    {
        foreach ([$from, $to] as $day) {
            if ($day !== null && !DocumentDates::date($day)) {
                throw new \InvalidArgumentException('The days are calendar dates Y-m-d.');
            }
        }

        if (!$this->installed()) {
            return;
        }

        $within = static fn (string $table) => static fn ($q) => $q
            ->where(static fn ($w) => $from === null ? $w->whereRaw('1 = 1') : $w->whereNull("{$table}.ends_on")->orWhere("{$table}.ends_on", '>=', $from))
            ->where(static fn ($w) => $to === null ? $w->whereRaw('1 = 1') : $w->whereNull("{$table}.starts_on")->orWhere("{$table}.starts_on", '<=', $to));
        $rows = $this->db()->table(self::TABLE . ' as p')->select('p.*')->where('p.environment', $environment)
            ->where(static fn ($q) => $q->where($within('p'))->orWhereExists(static fn ($o) => $o->selectRaw('1')->from(self::TABLE . ' as o')
                ->whereColumn('o.environment', 'p.environment')->whereColumn('o.connection_id', 'p.connection_id')
                ->whereColumn('o.source', 'p.original_source')->whereColumn('o.period_id', 'p.original_id')->where($within('o'))));

        foreach ($rows->lazyById(500, 'p.id', 'id') as $row) {
            yield $this->hydrate($row);
        }
    }

    /** @internal for the kernel */
    public function hydrate(object $row): ServicePeriodRecord
    {
        $time = static fn (mixed $v): ?string => $v === null ? null : Timestamp::format(Carbon::parse((string) $v, 'UTC'));

        return new ServicePeriodRecord(
            (string) $row->environment,
            (string) $row->connection_id,
            ServicePeriod::fromArray(json_decode((string) $row->data, true, 16, JSON_THROW_ON_ERROR)),
            $row->order_local_id === null ? null
                : Subject::of(['source' => $row->commerce_source, 'entity_type' => $row->order_local_type, 'entity_id' => (string) $row->order_local_id]),
            (string) $time($row->recorded_at),
            $time($row->completed_at),
        );
    }

    /**
     * @param \Closure(\Illuminate\Database\Query\Builder): mixed $scope
     * @return list<ServicePeriodRecord>
     */
    private function records(\Closure $scope): array
    {
        if (!$this->installed()) {
            return [];
        }

        $query = $this->db()->table(self::TABLE);
        $scope($query);

        return array_map($this->hydrate(...), $query->orderBy('id')->get()->all());
    }

    private function installed(): bool
    {
        return $this->db()->getSchemaBuilder()->hasTable(self::TABLE);
    }

    private function db(): DbConnection
    {
        return DB::connection($this->connection);
    }
}
