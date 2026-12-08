<?php

namespace Elcreator\aFina\Finance\Subscriptions;

use Elcreator\aFina\Finance\FinanceException;

/** The subscription invoice is already allocated to another order; an allocation is never moved. */
final class AllocationConflictException extends FinanceException
{
    public function __construct(
        public readonly string $invoiceRef,
        public readonly string $commerceSource,
        public readonly string $orderLocalType,
        public readonly string $orderLocalId,
    ) {
        parent::__construct("Subscription invoice {$invoiceRef} is already allocated to {$commerceSource}/{$orderLocalType}/{$orderLocalId}.");
    }
}
