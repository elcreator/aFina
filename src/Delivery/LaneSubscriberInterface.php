<?php

namespace Elcreator\aFina\Delivery;

use Elcreator\aFina\Events\EventRecord;

/**
 * A batch subscriber that tells delivery lanes apart (DeliveryLane). Its history records
 * come in their own handleHistoryBatch() calls, never mixed with live ones, and a
 * lingering worker run (`afina:deliver`) holds a partial batch of its live records until
 * the batch is full or the oldest ready one has waited lingerSeconds().
 */
interface LaneSubscriberInterface extends BatchRecordSubscriberInterface
{
    /** Seconds a partial live batch may wait for more ready records; 0 never waits. */
    public function lingerSeconds(): int;

    /**
     * Like handleBatch(), for history records: older events, in stream order, at most
     * maxBatchSize() of them, possibly several of one aggregate.
     *
     * @param list<EventRecord> $records
     * @return array<string, DeliveryOutcome> by event id; a record without an outcome is retried
     */
    public function handleHistoryBatch(array $records): array;
}
