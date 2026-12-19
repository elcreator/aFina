<?php

namespace Elcreator\aFina\Capabilities;

/**
 * A setting or permission a capability depends on. The package answers for its key in
 * {@see LiveCapabilities}; the remedy tells the owner what to switch on or grant.
 */
final readonly class CapabilityNeed
{
    public const SETTING = 'setting';
    public const PERMISSION = 'permission';

    private function __construct(public string $kind, public string $key, public string $remedy)
    {
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:\/-]{0,127}$/D', $key) !== 1) {
            throw new InvalidCapabilityException('The key of a capability need is 1 to 128 letters, digits or _ . : / -');
        }

        if (trim($remedy) === '') {
            throw new InvalidCapabilityException("The need {$key} says what to do when it is not met.");
        }
    }

    /** @param string $remedy translation key or plain text */
    public static function setting(string $key, string $remedy): self
    {
        return new self(self::SETTING, $key, $remedy);
    }

    /** @param string $remedy translation key or plain text */
    public static function permission(string $key, string $remedy): self
    {
        return new self(self::PERMISSION, $key, $remedy);
    }
}
