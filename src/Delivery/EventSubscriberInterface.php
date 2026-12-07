<?php

namespace Elcreator\aFina\Delivery;

use Elcreator\aFina\Events\IntegrationEvent;

/**
 * A durable consumer that `afina:deliver` calls once per delivery row.
 *
 * handle() may run more than once for the same event (a lost lease, a crash
 * before the ack, an operator redelivery), so effects must be idempotent on
 * the event id. Throw RetryableIntegrationException for transient failures and
 * PermanentIntegrationException for ones a retry cannot fix; any other
 * throwable is treated as transient. Throw ServiceUnavailableException when the
 * service itself is down: the delivery waits and the consumer pauses.
 */
interface EventSubscriberInterface
{
    /** Durable consumer id: package + connection + handler version, never a process id. */
    public function id(): string;

    /** @return list<string> event types, or SubscriptionRegistry::ALL */
    public function eventTypes(): array;

    public function handle(IntegrationEvent $event): DeliveryOutcome;
}
