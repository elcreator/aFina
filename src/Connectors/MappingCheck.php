<?php

namespace Elcreator\aFina\Connectors;

/**
 * A connector's answer on a mapping value ({@see MappingValueValidator}): valid, valid with the
 * value to store instead (e.g. "12" as 12), or invalid with a translatable message and, where the
 * connector found one, a suggested value the operator can save instead.
 */
final readonly class MappingCheck
{
    /** @param array<string, scalar> $replace placeholders of the message key */
    private function __construct(
        public bool $ok,
        public bool $normalized,
        public mixed $value,
        public string $message,
        public string $messageKey,
        public array $replace,
        public mixed $suggestion,
    ) {
    }

    public static function valid(): self
    {
        return new self(true, false, null, '', '', [], null);
    }

    /** Valid; $value is stored instead of the typed one. */
    public static function normalized(mixed $value): self
    {
        return new self(true, true, $value, '', '', [], null);
    }

    /**
     * @param string $message English text, free of secrets; shown when $messageKey has no translation
     * @param string $messageKey a full translation key such as `aDolibarr::global.mapping_product_unknown`
     * @param array<string, scalar> $replace
     * @param mixed $suggestion a value the operator may save instead; null for none
     */
    public static function invalid(string $message, string $messageKey = '', array $replace = [], mixed $suggestion = null): self
    {
        return new self(false, false, null, $message, $messageKey, $replace, $suggestion);
    }
}
