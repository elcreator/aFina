<?php

namespace Elcreator\aFina\Delivery;

use Elcreator\aFina\Events\EventRecord;

/**
 * A subscriber that needs to know about its delivery, such as how long it has been waiting
 * (DeliveryContext). `afina:deliver` calls handleInContext() instead of handle() or handleRecord()
 * for single deliveries, with the consumer's minimised view. Batch calls (handleBatch(),
 * handleHistoryBatch()) carry no context.
 */
interface ContextAwareSubscriberInterface extends EventSubscriberInterface
{
    public function handleInContext(EventRecord $record, DeliveryContext $context): DeliveryOutcome;
}
