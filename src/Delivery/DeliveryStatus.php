<?php

namespace Elcreator\aFina\Delivery;

/** Values of afina_deliveries.status. */
final class DeliveryStatus
{
    public const QUEUED = 'queued';
    public const RUNNING = 'running';
    public const RETRY = 'retry';
    public const SUCCEEDED = 'succeeded';
    public const DEAD = 'dead';
    public const IGNORED = 'ignored';
    public const CANCELLED = 'cancelled';

    /** Waiting for their next_at. */
    public const DUE = [self::QUEUED, self::RETRY];

    /** Settled for ordering: the next event of the aggregate may go to the same consumer. A dead one is not. */
    public const SETTLED = [self::SUCCEEDED, self::IGNORED, self::CANCELLED];
}
