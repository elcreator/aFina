<?php

namespace Elcreator\aFina\Security;

use Illuminate\Database\Connection;

/**
 * Creates core/custom/afina.secret with a fresh key (mode 0600 where the system has modes) when no key is configured.
 * Never overwrites a key file and never returns or prints the key. It creates none while values encrypted with an
 * earlier key are stored (EncryptedColumns): a new key could not read them, and a file key would also stand in for an
 * AFINA_SECRET that is set for the web server but not for the console. Used by the key migration and
 * `afina:secret:create`.
 */
final class SecretProvisioner
{
    public const CONFIGURED = 'configured';
    public const CREATED = 'created';
    public const STORED_VALUES = 'stored_values';
    public const NOT_WRITABLE = 'not_writable';

    public static function provision(Connection $db, ?string $secretFile = null): string
    {
        if (Crypt::isConfigured($secretFile)) {
            return self::CONFIGURED;
        }

        if (EncryptedColumns::anyStored($db)) {
            return self::STORED_VALUES;
        }

        return Crypt::provision($secretFile) ? self::CREATED : self::NOT_WRITABLE;
    }

    /** What an operator needs to do after an outcome; empty when nothing. */
    public static function advice(string $outcome): string
    {
        return match ($outcome) {
            self::STORED_VALUES => 'No encryption key is configured, but values encrypted with one are stored, so no new '
                . 'key was created. Restore the original AFINA_SECRET or core/custom/afina.secret.',
            self::NOT_WRITABLE => 'No encryption key could be created. Set AFINA_SECRET to 32 random bytes encoded as '
                . 'base64 or hex, or make core/custom writable and run php artisan afina:secret:create.',
            default => '',
        };
    }
}
