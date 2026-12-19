<?php

use Elcreator\aFina\Security\SecretProvisioner;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Creates the encryption key file when no key is configured (SecretProvisioner), so an install works without a manual
 * step. Where it cannot (values encrypted with an earlier key are stored, core/custom is not writable) it only warns,
 * so the migration run finishes; Overview and afina.health then report the missing key, and
 * `afina:secret:create` tries again later. No-op down(): a key is never deleted.
 */
return new class extends Migration {
    /** The key file path; null means the default. */
    public ?string $secretFile = null;

    public function up(): void
    {
        $advice = SecretProvisioner::advice(SecretProvisioner::provision(DB::connection(), $this->secretFile));

        if ($advice !== '') {
            error_log('aFina: ' . $advice);
        }
    }

    public function down(): void
    {
        // Intentionally empty: deleting the key would make every encrypted value unreadable.
    }
};
