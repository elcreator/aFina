<?php

namespace Elcreator\aFina\Delivery;

/**
 * The machine code a subscriber puts at the head of its error, such as `UNMAPPED_PRODUCT` in
 * `PermanentIntegrationException: UNMAPPED_PRODUCT: SKU A-1 is not mapped.` It is stored in
 * `afina_deliveries.error_code` next to last_error; rows written before that column are parsed
 * when shown.
 */
final class ErrorCode
{
    /** Width of the `error_code` column. */
    public const MAX = 64;

    /** `ShortClass: CODE: message` as subscribers write it; the code leads the message. */
    private const PATTERN = '/^(?:[A-Za-z]\w*: )?([A-Z][A-Z0-9_]{2,63}):/';

    public static function of(?string $error): ?string
    {
        return $error !== null && preg_match(self::PATTERN, $error, $m) === 1 ? $m[1] : null;
    }
}
