<?php

namespace Elcreator\aFina\Delivery;

/**
 * Which deliveries of one consumer DeliveryQueries::list() returns. Every set criterion must match; null and an
 * empty status list match everything.
 */
final readonly class DeliveryFilter
{
    /**
     * @param list<string> $statuses DeliveryStatus values
     * @param string|null $eventType such as `PaymentCaptured`
     * @param string|null $source the event's source
     * @param string|null $exceptSource leaves out events of this source, such as the package's own
     * @param string|null $entityType the event's `source_entity_type`
     * @param list<string>|null $entityIds the event's `source_entity_id` is one of these; an empty list matches nothing
     * @param string|null $errorContains the stored error text holds this text (the database may ignore case)
     * @param bool $withPayload also read each event's payload, as this consumer's minimisation policy shows it
     */
    public function __construct(
        public string $consumerId,
        public array $statuses = [],
        public ?string $eventType = null,
        public ?string $source = null,
        public ?string $exceptSource = null,
        public ?string $entityType = null,
        public ?array $entityIds = null,
        public ?string $errorContains = null,
        public bool $withPayload = false,
    ) {
        if ($consumerId === '' || strlen($consumerId) > 128) {
            throw new \InvalidArgumentException('A consumer id is 1 to 128 bytes.');
        }

        foreach ($statuses as $status) {
            if (!in_array($status, DeliveryStatus::ALL, true)) {
                throw new \InvalidArgumentException('Unknown delivery status; use the DeliveryStatus values.');
            }
        }

        foreach ($entityIds ?? [] as $id) {
            if (!is_string($id)) {
                throw new \InvalidArgumentException('Entity ids are strings.');
            }
        }

        if ($errorContains === '') {
            throw new \InvalidArgumentException('errorContains is null or a non-empty text.');
        }
    }
}
