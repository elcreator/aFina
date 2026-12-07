<?php

namespace Elcreator\aFina\Transport;

use Elcreator\aFina\Delivery\DeliveryOutcome;
use Elcreator\aFina\Delivery\RecordSubscriberInterface;
use Elcreator\aFina\Events\EventRecord;
use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFina\Events\SubscriptionRegistry;

/**
 * The `remote` consumer: pushes each delivery's minimised record through the bound
 * transport. Only a durable receipt settles the delivery; anything else retries
 * through the normal delivery backoff, which also keeps per-aggregate order.
 */
final class RemoteDeliverySubscriber implements RecordSubscriberInterface
{
    public const CONSUMER = 'remote';

    public function __construct(private RemoteTransportInterface $transport)
    {
    }

    public function id(): string
    {
        return self::CONSUMER;
    }

    public function eventTypes(): array
    {
        return [SubscriptionRegistry::ALL];
    }

    public function handle(IntegrationEvent $event): DeliveryOutcome
    {
        throw new \LogicException('The remote consumer needs the whole record: call handleRecord().');
    }

    public function handleRecord(EventRecord $record): DeliveryOutcome
    {
        $ack = $this->transport->push(new EventBatch([$record]));

        if (!$ack->active) {
            return DeliveryOutcome::retry('The remote transport is not active; nothing was sent.');
        }

        $receipt = $ack->receipt($record->event->event_id);

        if ($receipt === null) {
            return DeliveryOutcome::retry('The remote transport returned no receipt for the event.');
        }

        return match ($receipt->status) {
            EventReceipt::ACCEPTED, EventReceipt::DUPLICATE => DeliveryOutcome::succeeded($receipt->toArray()),
            EventReceipt::DEFERRED => DeliveryOutcome::retry('Deferred by the service: ' . $receipt->reason, $receipt->retryAfterSeconds),
            default => DeliveryOutcome::permanent(
                'Rejected by the service: ' . $receipt->reason,
                'Fix the event or the service policy, then redeliver or ignore the delivery.',
            ),
        };
    }
}
