<?php

namespace Elcreator\aFina\Security;

/** Masking for UI responses and logs. Secret values are write-only: never echoed back. */
final class SecretMask
{
    public const MASK = '********';

    /**
     * Replaces the listed secret fields: a set value becomes the mask, an empty one stays empty
     * so the UI can tell "set" from "not set" without learning anything about the value.
     *
     * @param array<string, mixed> $values
     * @param list<string> $secretKeys
     * @return array<string, mixed>
     */
    public static function fields(array $values, array $secretKeys): array
    {
        foreach ($secretKeys as $key) {
            if (array_key_exists($key, $values)) {
                $values[$key] = ($values[$key] === null || $values[$key] === '') ? '' : self::MASK;
            }
        }

        return $values;
    }

    /**
     * Removes known secret values from free text such as a log line or message.
     *
     * @param list<string> $secrets
     */
    public static function scrub(string $text, array $secrets): string
    {
        foreach ($secrets as $secret) {
            if ($secret !== '') {
                $text = str_replace($secret, self::MASK, $text);
            }
        }

        return $text;
    }
}
