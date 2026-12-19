<?php

namespace Elcreator\aFina\Delivery;

use Elcreator\aFina\Security\SecretMask;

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

    /** A code of upper-case words; only such a one is kept by {@see redact()}. */
    private const WORDS = '/^((?:[A-Za-z]\w*: )?)([A-Z]+(?:_[A-Z]+)+):(?:\s|$)/';

    public static function of(?string $error): ?string
    {
        return $error !== null && preg_match(self::PATTERN, $error, $m) === 1 ? $m[1] : null;
    }

    /**
     * {@see SecretMask::redact()} for an error with its code at the head: a long code looks like a token and would be
     * masked too. Everything after it is masked as in any other text.
     */
    public static function redact(string $error, int $limit = 1000): string
    {
        $text = SecretMask::redact($error, $limit);

        if (preg_match(self::WORDS, $error, $m) !== 1 || strlen($m[2]) > self::MAX || !str_starts_with($text, $m[1] . SecretMask::MASK . ':')) {
            return $text;
        }

        $text = $m[1] . $m[2] . substr($text, strlen($m[1] . SecretMask::MASK));

        return strlen($text) > $limit ? mb_strcut($text, 0, max(0, $limit - 3), 'UTF-8') . '...' : $text;
    }
}
