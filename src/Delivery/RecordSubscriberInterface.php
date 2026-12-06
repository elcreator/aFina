<?php

namespace Elcreator\aFina\Delivery;

use Elcreator\aFina\Events\EventRecord;

/**
 * A subscriber that needs the whole record (sequence positions, payload hash,
 * redactions), not just the envelope. `afina:deliver` calls handleRecord() instead
 * of handle() and passes the consumer's minimised view.
 */
interface RecordSubscriberInterface extends EventSubscriberInterface
{
    public function handleRecord(EventRecord $record): DeliveryOutcome;
}
