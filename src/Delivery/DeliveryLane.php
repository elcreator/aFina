<?php

namespace Elcreator\aFina\Delivery;

/**
 * Values of afina_deliveries.lane. `live` deliveries come from fan-out at publish time and
 * keep per-aggregate order. `history` deliveries are older events created by a catch-up:
 * they go only with what is left of a claim round, throttled, without aggregate order, and
 * never hold back a live delivery or wait for one.
 */
final class DeliveryLane
{
    public const LIVE = 'live';
    public const HISTORY = 'history';
}
