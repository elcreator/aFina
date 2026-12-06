<?php

/**
 * Public defaults, merged under `cms.settings.aFina`.
 *
 * Never put secrets here: credentials live in encrypted connection storage.
 */
return [
    // Master switch for the integration kernel.
    'enabled' => true,

    // Residency label stored with every event record (1 to 32 characters).
    'residency' => 'local',

    // afina:deliver. A partial override keeps the defaults of the keys it leaves out.
    'delivery' => [
        // Attempts before a failing delivery goes dead.
        'max_attempts' => 8,
        // Retry delay: base * 2^(attempt-1), capped, with jitter down to half of it.
        'backoff_base_seconds' => 30,
        'backoff_max_seconds' => 21600,
        // How long a claim lasts; a subscriber call must finish well within it.
        'lease_seconds' => 300,
        // Rows read per claim round.
        'batch_size' => 50,
    ],

    // Recoverable operations (OperationRunner).
    'operations' => [
        // How long a claim lasts. Longer than the slowest remote call: a lease that runs out
        // mid-call turns the operation unknown until recovery settles it.
        'lease_seconds' => 300,
    ],

    // Optional sCommerce adapter; it also needs sCommerce itself (PHP 8.4).
    'scommerce' => [
        'enabled' => true,
    ],
];
