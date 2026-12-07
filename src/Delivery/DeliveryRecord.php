<?php

namespace Elcreator\aFina\Delivery;

/** One delivery with its event's identity, as DeliveryQueries reads it. Times are UTC. */
final readonly class DeliveryRecord
{
    /**
     * @param string|null $errorCode the stored code (also the park code while parked), else parsed from the error
     * @param string $error the error text, redacted; '' when there is none
     * @param string $remedy what the operator should do, as stored: a translation key or text (Remedy::text() shows it); '' when none
     * @param array<string, mixed>|null $receipt what the subscriber kept with its success
     * @param \DateTimeImmutable|null $nextAt the next run of a queued, retrying or parked delivery
     * @param array<string, mixed>|null $payload only when asked for: the payload as the consumer's minimisation policy
     *                                          shows it; null when not asked for or the event cannot be read
     */
    public function __construct(
        public string $id,
        public string $consumerId,
        public string $eventId,
        public string $eventType,
        public string $source,
        public string $entityType,
        public string $entityId,
        public string $status,
        public int $attempts,
        public ?string $errorCode,
        public string $error,
        public string $remedy,
        public ?array $receipt,
        public ?\DateTimeImmutable $nextAt,
        public ?\DateTimeImmutable $createdAt,
        public ?\DateTimeImmutable $updatedAt,
        public ?\DateTimeImmutable $completedAt,
        public ?DeliveryPark $park,
        public ?array $payload = null,
    ) {
    }
}
