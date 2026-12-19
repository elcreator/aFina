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

    public static function of(?string $error): ?string
    {
        return $error !== null && preg_match(self::PATTERN, $error, $m) === 1 ? $m[1] : null;
    }

    /**
     * {@see SecretMask::redact()} for an error that begins with its own code. A long code looks like a token and would be
     * masked; it stays only when it is `$code`, which the subscriber named apart from the text. The text alone proves nothing.
     *
     * @param string $code as {@see DeliveryOutcome} or the `error_code` column has it, such as `acme.order_refused` for `ACME_ORDER_REFUSED`
     */
    public static function redact(string $error, string $code, int $limit = 1000): string
    {
        $text = SecretMask::redact($error, $limit);
        $code = strtoupper(str_replace('.', '_', $code));

        if (self::of($error) !== $code || !str_starts_with($text, ($head = substr($error, 0, (int) strpos($error, $code))) . SecretMask::MASK . ':')) {
            return $text;
        }

        $text = $head . $code . substr($text, strlen($head . SecretMask::MASK));

        return strlen($text) > $limit ? mb_strcut($text, 0, max(0, $limit - 3), 'UTF-8') . '...' : $text;
    }
}
