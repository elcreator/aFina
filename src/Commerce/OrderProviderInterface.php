<?php

namespace Elcreator\aFina\Commerce;

interface OrderProviderInterface
{
    /** @throws NotFoundException */
    public function get(string $localId): OrderSnapshot;
}
