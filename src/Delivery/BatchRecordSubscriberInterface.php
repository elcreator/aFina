<?php

namespace Elcreator\aFina\Delivery;

use Elcreator\aFina\Events\EventRecord;

/**
 * A record subscriber that takes several deliveries in one call. `afina:deliver`
 * gathers its claimed deliveries of one claim round, up to maxBatchSize(), and passes
 * their minimised views together; each delivery keeps its own lease and outcome.
 */
interface BatchRecordSubscriberInterface extends RecordSubscriberInterface
{
    /** Most records one handleBatch() call takes; 1 delivers each record through handleRecord(). */
    public function maxBatchSize(): int;

    /**
     * Throwing applies to every record of the batch, as in handleRecord().
     *
     * @param list<EventRecord> $records distinct events in stream order, at most one per aggregate
     * @return array<string, DeliveryOutcome> by event id; a record without an outcome is retried
     */
    public function handleBatch(array $records): array;
}
