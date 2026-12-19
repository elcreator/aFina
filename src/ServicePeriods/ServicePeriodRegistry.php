<?php

namespace Elcreator\aFina\ServicePeriods;

use Carbon\Carbon;
use Elcreator\aFina\Delivery\Subject;
use Elcreator\aFina\Events\EventValidator;
use Illuminate\Database\Connection as DbConnection;
use Illuminate\Support\Facades\DB;

/**
 * Where a package records the service periods it sold and what changed them, with or without a shop order. Connectors
 * and the accountant's export read them with ServicePeriodQueries. Each call is one transaction on the kernel
 * connection, joining the caller's when one is open.
 *
 * A period is recorded once per environment, connection, source and id. Reporting it again, as a repeated webhook
 * does, changes nothing. A report that knows more fills in what was unknown. One that contradicts a known fact is
 * refused: an upgrade, a cancellation or a credit is an entry of its own that names the original.
 *
 * It holds no money movement, posting or recognition entry, and publishes no event.
 */
final class ServicePeriodRegistry
{
    public function __construct(private ServicePeriodQueries $queries = new ServicePeriodQueries(), private ?string $connection = null)
    {
    }

    /**
     * @param string $environment live or test
     * @param list<ServicePeriod> $periods all or none of them are recorded
     * @param Subject|null $order what these entries were sold or credited with; the original of a change keeps its own
     * @param string $connectionId the connection the ids belong to, '' when they are the package's own
     * @return list<ServicePeriodRecord> in the order given
     * @throws ServicePeriodException an entry contradicts the recorded one
     */
    public function record(string $environment, array $periods, ?Subject $order = null, string $connectionId = ''): array
    {
        if (!in_array($environment, ['live', 'test'], true) || !EventValidator::boundedString($connectionId, 0, 64)) {
            throw new \InvalidArgumentException('A service period is recorded for live or test, and a connection id has at most 64 characters.');
        }

        // Entries of one report may be in several currencies, but none is there twice.
        foreach ($periods as $period) {
            ServicePeriod::assertList([$period]);
        }

        $keys = array_map(static fn (ServicePeriod $p) => $p->key(), $periods);

        if (!array_is_list($periods) || count(array_unique($keys)) !== count($keys)) {
            throw new \InvalidArgumentException('Service periods are a list without repeated ones.');
        }

        return $this->db()->transaction(function (DbConnection $db) use ($environment, $periods, $order, $connectionId, $keys) {
            $records = [];
            $sorted = $periods;
            usort($sorted, static fn (ServicePeriod $a, ServicePeriod $b) => strcmp($a->key(), $b->key())); // one lock order for concurrent reports

            foreach ($sorted as $period) {
                $records[$period->key()] = $this->put($db, $environment, $connectionId, $period, $order);
            }

            return array_map(static fn (string $key) => $records[$key], $keys);
        });
    }

    private function put(DbConnection $db, string $environment, string $connectionId, ServicePeriod $period, ?Subject $order): ServicePeriodRecord
    {
        $identity = ['environment' => $environment, 'connection_id' => $connectionId, 'source' => $period->source, 'period_id' => $period->id];
        $now = Carbon::now('UTC')->format('Y-m-d H:i:s.v');
        // insertOrIgnore: a concurrent first report does not abort the caller's transaction on PostgreSQL.
        $db->table(ServicePeriodQueries::TABLE)->insertOrIgnore($identity + self::columns($period, $order) + ['recorded_at' => $now]);
        $row = $db->table(ServicePeriodQueries::TABLE)->where($identity)->lockForUpdate()->first();
        $known = $this->queries->hydrate($row);
        $fields = $known->period->contradictions($period);

        if ($known->order !== null && $order !== null && $known->order->key() !== $order->key()) {
            $fields[] = 'order';
        }

        try {
            $filled = $fields === [] ? $known->period->filledFrom($period) : null;
        } catch (\InvalidArgumentException) {
            $filled = null; // each is valid, but they do not fit together, such as an end before the start
        }

        if ($filled === null) {
            throw new ServicePeriodException($period->key(), $fields === [] ? ['start, end or amount'] : $fields);
        }

        if ($filled->toArray() === $known->period->toArray() && ($order === null || $known->order !== null)) {
            return $known;
        }

        $db->table(ServicePeriodQueries::TABLE)->where('id', $row->id)->update(self::columns($filled, $known->order ?? $order) + ['completed_at' => $now]);

        return $this->queries->hydrate($db->table(ServicePeriodQueries::TABLE)->where('id', $row->id)->first());
    }

    /** @return array<string, mixed> */
    private static function columns(ServicePeriod $period, ?Subject $order): array
    {
        [$source, $id] = $period->original === null ? [null, null] : ServicePeriod::ref($period->original);

        return [
            'original_source' => $source,
            'original_id' => $id,
            'subscription_id' => $period->subscriptionId,
            'starts_on' => $period->firstDay(),
            'ends_on' => $period->lastDay(),
            'commerce_source' => $order?->source,
            'order_local_type' => $order?->entityType,
            'order_local_id' => $order?->entityId,
            'data' => json_encode($period->toArray(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ];
    }

    private function db(): DbConnection
    {
        return DB::connection($this->connection);
    }
}
