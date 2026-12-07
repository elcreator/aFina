<?php

/**
 * Stand-ins for the delegated payment operations of sCommerce 1.5 (`DelegatedPaymentOperationsInterface`,
 * `PaymentOperationRequest`, `PaymentOperationResult`). Same signatures, except that the order and
 * the ledger row are typed as models: the stubs have no `sOrder`, whose presence is the capability guard.
 */

namespace Seiger\sCommerce\Interfaces {
    use Seiger\sCommerce\Payment\PaymentOperationRequest;
    use Seiger\sCommerce\Payment\PaymentOperationResult;

    interface DelegatedPaymentOperationsInterface extends PaymentMethodInterface
    {
        public function supportsPaymentOperation(string $action): bool;

        public function runPaymentOperation(PaymentOperationRequest $request): PaymentOperationResult;
    }
}

namespace Seiger\sCommerce\Payment {
    use Illuminate\Database\Eloquent\Model;

    final readonly class PaymentOperationRequest
    {
        public function __construct(
            public string $action,
            public Model $order,
            public Model $payment,
            public ?float $amount,
            public string $currency,
            public string $reason,
            public string $idempotencyKey,
            public int $actorId,
        ) {
        }
    }

    final readonly class PaymentOperationResult
    {
        public const SUCCEEDED = 'succeeded';
        public const PENDING = 'pending';
        public const FAILED = 'failed';

        public function __construct(
            public string $outcome,
            public ?string $providerRef = null,
            public string $message = '',
            public array $metadata = [],
        ) {
        }
    }
}
