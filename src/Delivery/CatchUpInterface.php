<?php

namespace Elcreator\aFina\Delivery;

/**
 * Creates delivery rows a consumer missed while it was not subscribed. The delivery
 * worker calls it before each claim round, so caught-up rows exist before later
 * events of the same aggregate are claimed.
 */
interface CatchUpInterface
{
    /** @return int delivery rows created */
    public function catchUp(): int;
}
