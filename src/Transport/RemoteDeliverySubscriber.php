<?php

namespace Elcreator\aFina\Transport;

use Elcreator\aFina\Delivery\DeliveryOutcome;
use Elcreator\aFina\Delivery\LaneSubscriberInterface;
use Elcreator\aFina\Events\EventRecord;
use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFina\Events\SubscriptionRegistry;

/**
 * The `remote` consumer: pushes each delivery's minimised record through the bound
 * transport. Only a durable receipt settles the delivery and only `rejected` buries it.
 * An inactive transport, a deferral or a missing receipt waits without using up an
 * attempt; a thrown error retries through the normal backoff. Per-aggregate order holds
 * for live deliveries.
 *
 * With a batch size above 1, the delivery worker pushes up to that many ready
 * records at once, never more than the transport's own maxBatchSize. History records
 * go in their own pushes, marked EventBatch::HISTORY.
 */
final class RemoteDeliverySubscriber implements LaneSubscriberInterface
{
    public const CONSUMER = 'remote';

    /**
     * @param int $batchSize most records per push; 1 pushes each record alone
     * @param int $lingerSeconds how long a lingering worker holds a partial live batch; 0 never
     */
    public function __construct(private RemoteTransportInterface $transport, private int $batchSize = 1, private int $lingerSeconds = 0)
    {
        if ($batchSize < 1 || $batchSize > EventBatch::MAX_RECORDS) {
            throw new \InvalidArgumentException('A batch size is 1 to ' . EventBatch::MAX_RECORDS . '.');
        }

        if ($lingerSeconds < 0) {
            throw new \InvalidArgumentException('Linger seconds are 0 or more.');
        }
    }

    public function id(): string
    {
        return self::CONSUMER;
    }

    public function eventTypes(): array
    {
        return [SubscriptionRegistry::ALL];
    }

    public function maxBatchSize(): int
    {
        return $this->batchSize === 1 ? 1 : min($this->batchSize, $this->transport->capabilities()->maxBatchSize);
    }

    public function lingerSeconds(): int
    {
        return $this->maxBatchSize() > 1 ? $this->lingerSeconds : 0;
    }

    public function handle(IntegrationEvent $event): DeliveryOutcome
    {
        throw new \LogicException('The remote consumer needs the whole record: call handleRecord().');
    }

    public function handleRecord(EventRecord $record): DeliveryOutcome
    {
        return self::outcome($this->transport->push(new EventBatch([$record])), $record->event->event_id);
    }

    public function handleBatch(array $records): array
    {
        return self::outcomes($this->transport->push(new EventBatch($records)), $records);
    }

    public function handleHistoryBatch(array $records): array
    {
        return self::outcomes($this->transport->push(new EventBatch($records, EventBatch::HISTORY)), $records);
    }

    /**
     * @param list<EventRecord> $records
     * @return array<string, DeliveryOutcome>
     */
    private static function outcomes(TransportAcknowledgement $ack, array $records): array
    {
        $outcomes = [];

        foreach ($records as $record) {
            $outcomes[$record->event->event_id] = self::outcome($ack, $record->event->event_id);
        }

        return $outcomes;
    }

    private static function outcome(TransportAcknowledgement $ack, string $eventId): DeliveryOutcome
    {
        if (!$ack->active) {
            return DeliveryOutcome::wait(DeliveryOutcome::INACTIVE, 'The remote transport is not active; nothing was sent.');
        }

        $receipt = $ack->receipt($eventId);

        if ($receipt === null) {
            return DeliveryOutcome::wait(DeliveryOutcome::NO_RECEIPT, 'The remote transport returned no receipt for the event.');
        }

        return match ($receipt->status) {
            EventReceipt::ACCEPTED, EventReceipt::DUPLICATE => DeliveryOutcome::succeeded($receipt->toArray(), $receipt->ledgerIndex, $receipt->entryHash),
            EventReceipt::DEFERRED => DeliveryOutcome::wait(DeliveryOutcome::DEFERRED, 'Deferred by the service: ' . $receipt->reason, $receipt->retryAfterSeconds),
            default => DeliveryOutcome::permanent(
                'Rejected by the service: ' . $receipt->reason,
                'Fix the event or the service policy, then redeliver or ignore the delivery.',
                EventReceipt::REJECTED,
            ),
        };
    }
}
