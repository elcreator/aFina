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

    /**
     * Best-effort scrub of free text whose secrets are not known up front, such as
     * an exception message: URL credentials, authorization values, secret-named
     * key/value pairs and long opaque tokens are masked, whitespace is collapsed
     * and the result is cut to $limit bytes.
     */
    public static function redact(string $text, int $limit = 1000): string
    {
        // Valid UTF-8 for the /u pattern and the database; bounded input keeps the patterns cheap.
        $text = mb_scrub(mb_strcut($text, 0, max(8192, $limit * 2), 'UTF-8'), 'UTF-8');
        $text = preg_replace([
            '~\b([a-z][a-z0-9+.\-]*://)[^\s/@:]+:[^\s/@]*@~i',
            '~\b(Bearer|Basic|Digest|Token)\s+[^\s,;"\']+~i',
            '~(["\']?[\w.\-]*(?:pass(?:word|wd)?|pwd|secret|token|api[_\-]?key|apikey|access[_\-]?key|private[_\-]?key|authorization|auth|signature|credentials?|cookie|session)[\w.\-]*["\']?\s*[:=]\s*)(["\']?)[^\s"\'&,;}]+~i',
            // Hyphens excluded so UUIDs (event ids) stay readable.
            '~[A-Za-z0-9_+/]{32,}={0,2}~',
        ], [
            '$1' . self::MASK . '@',
            '$1 ' . self::MASK,
            '$1$2' . self::MASK,
            self::MASK,
        ], $text) ?? '';

        $text = trim((string) preg_replace('~\s+~u', ' ', $text));

        return strlen($text) > $limit ? mb_strcut($text, 0, max(0, $limit - 3), 'UTF-8') . '...' : $text;
    }
}
