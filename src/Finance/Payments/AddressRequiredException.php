<?php

namespace Elcreator\aFina\Finance\Payments;

use Elcreator\aFina\Finance\FinanceException;

/** No new payment or subscription checkout is opened without the payer's complete address. Nothing was sent to the provider. */
final class AddressRequiredException extends FinanceException
{
    public const CODE = 'AFINA_ADDRESS_REQUIRED';

    /** @param list<string> $missing fields of Addresses\AddressCheck */
    public function __construct(public readonly array $missing)
    {
        parent::__construct('The order has no complete address of the payer; it lacks: ' . implode(', ', $missing) . '.');
    }
}
