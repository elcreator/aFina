<?php

namespace Elcreator\aFina\Transport;

/** Per-event receipts for one push. An inactive transport sent nothing and acknowledges nothing. */
final readonly class TransportAcknowledgement
{
    /** @var array<string, EventReceipt> */
    private array $receipts;

    /** @param list<EventReceipt> $receipts */
    public function __construct(public bool $active, array $receipts = [])
    {
        if (!$active && $receipts !== []) {
            throw new \InvalidArgumentException('An inactive transport cannot acknowledge events.');
        }

        $byId = [];

        foreach ($receipts as $receipt) {
            if (!$receipt instanceof EventReceipt || isset($byId[$receipt->eventId])) {
                throw new \InvalidArgumentException('Receipts are EventReceipt values, one per event.');
            }

            $byId[$receipt->eventId] = $receipt;
        }

        $this->receipts = $byId;
    }

    public static function inactive(): self
    {
        return new self(false);
    }

    public function receipt(string $eventId): ?EventReceipt
    {
        return $this->receipts[$eventId] ?? null;
    }

    /** @return list<EventReceipt> */
    public function receipts(): array
    {
        return array_values($this->receipts);
    }
}
