<?php

namespace Elcreator\aFina\ServicePeriods;

use Elcreator\aFina\Delivery\Subject;

/** A service period as aFina holds it, see ServicePeriodRegistry. */
final readonly class ServicePeriodRecord
{
    /**
     * @param string $connectionId the connection its ids belong to, '' when none
     * @param Subject|null $order what it was sold or credited with: a shop order, or the record of the paid period without a shop
     * @param string $recordedAt when aFina first heard of it, UTC; no date of the service, the invoice or the payment
     * @param string|null $completedAt when a fact that was unknown was last filled in, UTC
     */
    public function __construct(
        public string $environment,
        public string $connectionId,
        public ServicePeriod $period,
        public ?Subject $order,
        public string $recordedAt,
        public ?string $completedAt = null,
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'environment' => $this->environment,
            'connection_id' => $this->connectionId,
            'period' => $this->period->toArray(),
            'unknown' => $this->period->unknowns(),
            'order' => $this->order?->toArray(),
            'recorded_at' => $this->recordedAt,
            'completed_at' => $this->completedAt,
        ];
    }
}
