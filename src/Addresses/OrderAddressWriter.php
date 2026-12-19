<?php

namespace Elcreator\aFina\Addresses;

/** Writes the payer's address into an order of a shop, for an operator who completes it in aFina. Bound by the order source. */
interface OrderAddressWriter
{
    /** The order source it writes for, such as `scommerce`. */
    public function source(): string;

    /**
     * Stores the given fields of the payer's address and keeps the others; the source then reports the changed order.
     *
     * @param array<string, string> $fields by field of AddressCheck; the country as its code
     * @param string $actor `manager:5`
     * @throws \Elcreator\aFina\Commerce\NotFoundException when the order does not exist any more
     */
    public function write(string $localId, array $fields, string $actor): void;
}
