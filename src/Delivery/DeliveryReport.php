<?php

namespace Elcreator\aFina\Delivery;

/** Counters of a worker run. */
final class DeliveryReport
{
    public int $claimed = 0;
    public int $succeeded = 0;
    public int $retried = 0;
    public int $dead = 0;
    /** Deliveries parked (DeliveryOutcome::park()) in this run, also the ones parked again. */
    public int $parked = 0;
    /** Completions rejected because the lease had been taken over. */
    public int $fenced = 0;

    public function record(string $result): void
    {
        match ($result) {
            DeliveryStatus::SUCCEEDED => $this->succeeded++,
            DeliveryStatus::RETRY => $this->retried++,
            DeliveryStatus::DEAD => $this->dead++,
            DeliveryStatus::PARKED => $this->parked++,
            DeliveryWorker::FENCED => $this->fenced++,
        };
    }

    public function add(self $other): void
    {
        $this->claimed += $other->claimed;
        $this->succeeded += $other->succeeded;
        $this->retried += $other->retried;
        $this->dead += $other->dead;
        $this->parked += $other->parked;
        $this->fenced += $other->fenced;
    }

    /** @return array{claimed: int, succeeded: int, retried: int, dead: int, fenced: int, parked: int} */
    public function toArray(): array
    {
        return [
            'claimed' => $this->claimed,
            'succeeded' => $this->succeeded,
            'retried' => $this->retried,
            'dead' => $this->dead,
            'fenced' => $this->fenced,
            'parked' => $this->parked,
        ];
    }
}
