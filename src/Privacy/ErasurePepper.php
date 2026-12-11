<?php

namespace Elcreator\aFina\Privacy;

use Elcreator\aFina\Security\Crypt;
use Elcreator\aFina\Security\CryptException;

/**
 * The key of erasure marks: `AFINA_ERASURE_PEPPER`, else the file `core/custom/afina-erasure.pepper` (32 random bytes
 * as base64 or hex). Unlike the encryption secret it is never rotated: a new pepper makes every existing mark
 * unreadable, so a missing one fails closed instead of being created on the fly.
 */
final class ErasurePepper
{
    public const ENV = 'AFINA_ERASURE_PEPPER';

    private function __construct(private string $key)
    {
    }

    public static function fromKey(string $encoded): self
    {
        try {
            return new self(Crypt::decodeKey($encoded));
        } catch (CryptException) {
            throw new ErasurePepperException('The erasure pepper must be 32 random bytes encoded as base64 or hex.');
        }
    }

    public static function fromEnvironment(?string $file = null): self
    {
        $file ??= self::defaultFile();
        $value = self::env();

        if ($value === '' && file_exists($file)) {
            $read = is_file($file) && is_readable($file) ? file_get_contents($file) : false;

            if ($read === false) {
                throw new ErasurePepperException('The erasure pepper file core/custom/afina-erasure.pepper cannot be read.');
            }

            $value = trim($read);

            if ($value === '') {
                throw new ErasurePepperException('The erasure pepper file core/custom/afina-erasure.pepper is empty.');
            }
        }

        if ($value === '') {
            throw new ErasurePepperException('No erasure pepper is configured: set AFINA_ERASURE_PEPPER to '
                . '32 random bytes encoded as base64 or hex, or make core/custom writable and run the migration '
                . 'key_afina_erasure_marks again to create core/custom/afina-erasure.pepper.');
        }

        return self::fromKey($value);
    }

    /** Whether a pepper is set at all, usable or not: a value in the environment or a file at the pepper path. */
    public static function isConfigured(?string $file = null): bool
    {
        return self::env() !== '' || file_exists($file ?? self::defaultFile());
    }

    /** Creates the pepper file once when no pepper is configured; never overwrites. Returns whether it created it. */
    public static function provision(?string $file = null): bool
    {
        return self::env() === '' && Crypt::provisionFile($file ?? self::defaultFile());
    }

    public static function defaultFile(): string
    {
        return (defined('EVO_CORE_PATH') ? EVO_CORE_PATH : '') . 'custom/afina-erasure.pepper';
    }

    /** The mark of an identifier given as its sha256 hex digest, so stored digests can be converted without it. */
    public function mark(string $digest): string
    {
        return hash_hmac('sha256', $digest, $this->key);
    }

    private static function env(): string
    {
        $value = getenv(self::ENV);

        return trim(is_string($value) ? $value : (string) ($_ENV[self::ENV] ?? ''));
    }
}
