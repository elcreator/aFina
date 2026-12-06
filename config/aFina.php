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

    // Connector webhooks (POST afina/webhooks/{connection public id}).
    'webhooks' => [
        // Larger bodies are refused with 413 before any processing.
        'max_body_bytes' => 262144,
        // Time limit for one request, in seconds.
        'max_seconds' => 20,
        // Accepted clock difference for schemes with a signed timestamp.
        'replay_tolerance_seconds' => 300,
        // Keep the raw body in the receipt. Off: only its hash and size are kept.
        'store_body' => false,
    ],
];
