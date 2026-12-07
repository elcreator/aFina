<?php

namespace Elcreator\aFina\Transport;

use Elcreator\aFina\Delivery\DeliveryLane;
use Elcreator\aFina\Events\EventRecord;

/**
 * A bounded, non-empty list of records with distinct event ids, in stream order as given.
 * A batch carries one delivery lane: live records keep per-aggregate order, history
 * records are older events sent without it.
 */
final readonly class EventBatch
{
    public const MAX_RECORDS = 1000;
    public const LIVE = DeliveryLane::LIVE;
    public const HISTORY = DeliveryLane::HISTORY;

    /** @var list<EventRecord> */
    public array $records;

    /** @param list<EventRecord> $records */
    public function __construct(array $records, public string $lane = self::LIVE)
    {
        if ($records === [] || count($records) > self::MAX_RECORDS) {
            throw new \InvalidArgumentException('A batch holds 1 to ' . self::MAX_RECORDS . ' records.');
        }

        if ($lane !== self::LIVE && $lane !== self::HISTORY) {
            throw new \InvalidArgumentException('A batch lane is live or history.');
        }

        $ids = [];

        foreach ($records as $record) {
            if (!$record instanceof EventRecord) {
                throw new \InvalidArgumentException('A batch holds EventRecord values only.');
            }

            if (isset($ids[$record->event->event_id])) {
                throw new \InvalidArgumentException("Event {$record->event->event_id} is in the batch twice.");
            }

            $ids[$record->event->event_id] = true;
        }

        $this->records = array_values($records);
    }

    /** @return list<string> */
    public function eventIds(): array
    {
        return array_map(static fn (EventRecord $r) => $r->event->event_id, $this->records);
    }
}
