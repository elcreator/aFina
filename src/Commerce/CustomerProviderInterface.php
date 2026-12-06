<?php

namespace Elcreator\aFina\Commerce;

interface CustomerProviderInterface
{
    /** @throws NotFoundException */
    public function getCustomer(string $localId): CustomerSnapshot;

    /**
     * @param string $guestIdentity token from {@see OrderSnapshot::$guestIdentity}
     * @throws NotFoundException
     */
    public function getGuest(string $guestIdentity): CustomerSnapshot;
}
