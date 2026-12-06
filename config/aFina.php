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
];
