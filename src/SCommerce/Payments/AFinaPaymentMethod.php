<?php

namespace Elcreator\aFina\SCommerce\Payments;

use Illuminate\Container\Container;
use Seiger\sCommerce\Interfaces\DelegatedPaymentOperationsInterface;
use Seiger\sCommerce\Interfaces\InstallmentPaymentMethodInterface;
use Seiger\sCommerce\Payment\BasePaymentMethod;
use Seiger\sCommerce\Payment\PaymentOperationRequest;
use Seiger\sCommerce\Payment\PaymentOperationResult;

/*
 * Declared once, in one of two shapes: sCommerce stores this class name in `s_payment_methods.class`,
 * so it cannot be split by version. An sCommerce with delegated payment operations gets the refund
 * button; an older one the plain method.
 */
if (interface_exists(DelegatedPaymentOperationsInterface::class)) {
    /**
     * One `s_payment_methods` row per aFina payment connection and method code (card, paypal, ...).
     * sCommerce builds it with `new AFinaPaymentMethod($identifier)` for each active row; the admin
     * switches the row on and off, orders it and names it in the sCommerce manager.
     *
     * Implements the installment marker: it charges only `payment_request` amounts, so pay links
     * and pay buttons always pass one. Runs manager refunds of the order screen through aFina
     * (PaymentOperations); capture and cancel are not offered.
     */
    class AFinaPaymentMethod extends BasePaymentMethod implements InstallmentPaymentMethodInterface, DelegatedPaymentOperationsInterface
    {
        use AFinaPaymentMethodTrait;

        public function supportsPaymentOperation(string $action): bool
        {
            return $action === 'refund' && (self::operations()?->supportsRefund((string) $this->method->identifier) ?? false);
        }

        public function runPaymentOperation(PaymentOperationRequest $request): PaymentOperationResult
        {
            return self::operations()?->run($request)
                ?? new PaymentOperationResult(PaymentOperationResult::FAILED, null, (string) __('aFina::global.refund_refused_refund_unsupported'));
        }

        private static function operations(): ?PaymentOperations
        {
            $app = Container::getInstance();

            return $app->bound(PaymentOperations::class) ? $app->make(PaymentOperations::class) : null;
        }
    }
} else {
    /** The same method for an sCommerce without delegated payment operations: no refund button. */
    class AFinaPaymentMethod extends BasePaymentMethod implements InstallmentPaymentMethodInterface
    {
        use AFinaPaymentMethodTrait;
    }
}
