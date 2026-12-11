<?php

/**
 * Loads AFinaPaymentMethod against the sCommerce stubs without the delegated payment operations,
 * as on an sCommerce older than 1.5, in a fresh process, and prints what it declares as JSON.
 */

define('AFINA_STUBS_WITHOUT_DELEGATED_OPERATIONS', true);

require dirname(__DIR__) . '/autoload.php';
if (!(PHP_VERSION_ID >= 80400 && interface_exists('Seiger\\sCommerce\\Interfaces\\PaymentMethodInterface'))) {
    require __DIR__ . '/SCommerceStubs.php';
}

use Elcreator\aFina\SCommerce\Payments\AFinaPaymentMethod;

$implements = class_implements(AFinaPaymentMethod::class);

echo json_encode([
    'delegated' => interface_exists('Seiger\sCommerce\Interfaces\DelegatedPaymentOperationsInterface', false),
    'installment' => isset($implements['Seiger\sCommerce\Interfaces\InstallmentPaymentMethodInterface']),
    'refunds' => method_exists(AFinaPaymentMethod::class, 'runPaymentOperation'),
    'name' => method_exists(AFinaPaymentMethod::class, 'processPayment'),
]);
