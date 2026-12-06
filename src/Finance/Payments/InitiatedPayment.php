<?php

namespace Elcreator\aFina\Finance\Payments;

use Elcreator\aFina\Finance\Data\PaymentResult;
use Elcreator\aFina\Operations\OperationResult;

final readonly class InitiatedPayment
{
    public function __construct(
        public string $paymentId,
        public string $status,
        public OperationResult $operation,
        public ?PaymentResult $result,
    ) {
    }
}
