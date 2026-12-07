<?php

namespace Elcreator\aFina\Delivery;

/**
 * The connector's service is down: it cannot be reached, timed out or answers that it is
 * unavailable. A delivery that throws it waits without using up an attempt and pauses its
 * consumer at once (DeliveryOutcome::wait() with `inactive`); one probe delivery per probe
 * interval finds out when the service is back. Errors of one event, such as a missing
 * mapping or an order the shop has not recorded yet, stay plain retryable exceptions.
 *
 * Background jobs treat it as any RetryableIntegrationException.
 */
class ServiceUnavailableException extends RetryableIntegrationException
{
}
