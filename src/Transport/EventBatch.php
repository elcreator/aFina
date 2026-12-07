<?php

namespace Elcreator\aFina\Transport;

use Elcreator\aFina\Events\EventRecord;

/** A bounded, non-empty list of records with distinct event ids, in stream order as given. */
final readonly class EventBatch
{
    public const MAX_RECORDS = 1000;

    /** @var list<EventRecord> */
    public array $records;

    /** @param list<EventRecord> $records */
    public function __construct(array $records)
    {
        if ($records === [] || count($records) > self::MAX_RECORDS) {
            throw new \InvalidArgumentException('A batch holds 1 to ' . self::MAX_RECORDS . ' records.');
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
