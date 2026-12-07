<?php

/**
 * English source messages. The only locale edited by hand; other locales are
 * produced from it by a translator.
 */
return [
    'module_name' => 'aFina',
    'module_description' => 'Integrations with accounting, ERP and payment services',
    'permissions_group' => 'aFina',
    'permission_view' => 'View aFina (connections, events, deliveries, operations)',
    'permission_manage' => 'Manage aFina (connections, mappings, deliveries, hosted transport)',
    'permission_refund' => 'Refund payments through aFina (not included in Manage aFina)',
    'permission_capture' => 'Capture payments through aFina (not included in Manage aFina)',

    // sCommerce payment methods backed by an aFina payment connection.
    'scommerce_method_type' => 'aFina payment',
    'scommerce_setting_icon' => 'Icon name for the theme (e.g. card, paypal)',
    'scommerce_setting_css_class' => 'CSS classes for the theme',
    'scommerce_setting_brand' => 'Brand shown by the theme',
    'scommerce_style' => 'Payment method list',
    'scommerce_pay' => 'Pay :amount :currency',
    'scommerce_payment_unavailable' => 'This payment method is currently unavailable. Please choose another one.',
    'scommerce_order_not_found' => 'The order could not be found.',
    'scommerce_nothing_due' => 'Nothing is due for this order right now.',
    'scommerce_payment_request_invalid' => 'The payment request does not match the order.',
    'scommerce_test_refused' => 'Test payments need a signed-in user with a test connection; no payment was opened.',
    'scommerce_payment_failed' => 'The payment could not be opened. Please try again later.',
    'scommerce_payment_declined' => 'The payment provider declined the payment.',
    'scommerce_ledger_currency_mismatch' => 'The captured currency differs from the order currency. Record the payment manually after checking the provider account.',
    'scommerce_ledger_conflict' => 'The sCommerce payments ledger already has this provider reference with other values. Check the order payments.',
    'scommerce_ledger_rejected' => 'The sCommerce payments ledger rejected the capture. Check the order and the payment.',
    'scommerce_minimisation_policy_missing' => 'The sCommerce ledger consumer received a minimised view without its fields. Restore its allowlist policy.',
];
