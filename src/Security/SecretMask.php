<?php

namespace Elcreator\aFina\Security;

/** Masking for UI responses and logs. Secret values are write-only: never echoed back. */
final class SecretMask
{
    public const MASK = '********';

    /** Field names that hold credentials, matched anywhere in a key. */
    private const SECRET_NAME = '(?:pass(?:word|wd)?|pwd|secret|token|api[_\-]?key|apikey|access[_\-]?key|private[_\-]?key|authorization|auth|signature|credentials?|cookie|session)';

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
     * Masks a nested structure such as a request body before it is stored: values under
     * the listed keys or under secret-like names (password, token, api_key, ...) are
     * masked at any depth, and other strings go through redact().
     *
     * @param array<array-key, mixed> $values
     * @param list<string> $secretKeys compared case-insensitively
     * @return array<array-key, mixed>
     */
    public static function tree(array $values, array $secretKeys = [], int $leafLimit = 2000): array
    {
        $listed = array_map('strtolower', $secretKeys);

        foreach ($values as $key => $value) {
            if (is_string($key) && (in_array(strtolower($key), $listed, true) || self::isSecretName($key))) {
                $values[$key] = ($value === null || $value === '' || $value === []) ? '' : self::MASK;
            } elseif (is_array($value)) {
                $values[$key] = self::tree($value, $secretKeys, $leafLimit);
            } elseif (is_string($value)) {
                $values[$key] = self::redact($value, $leafLimit);
            }
        }

        return $values;
    }

    /**
     * Masks only values under secret-like key names, at any depth; every other value stays
     * exactly as given, for showing a person what will run.
     *
     * @param array<array-key, mixed> $values
     * @return array<array-key, mixed>
     */
    public static function secretKeys(array $values): array
    {
        foreach ($values as $key => $value) {
            if (is_string($key) && self::isSecretName($key)) {
                $values[$key] = ($value === null || $value === '' || $value === []) ? '' : self::MASK;
            } elseif (is_array($value)) {
                $values[$key] = self::secretKeys($value);
            }
        }

        return $values;
    }

    /** Whether a field name looks like it holds a credential (password, token, api_key, ...). */
    public static function isSecretName(string $key): bool
    {
        return preg_match('~' . self::SECRET_NAME . '~i', $key) === 1;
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
     * and the result is cut to $limit bytes. A long code of upper-case words such as
     * ORDER_HAS_NO_CUSTOMER_EMAIL_ADDRESS stays readable when it stands alone.
     */
    public static function redact(string $text, int $limit = 1000): string
    {
        // Valid UTF-8 for the /u pattern and the database; bounded input keeps the patterns cheap.
        $input = mb_strcut($text, 0, max(8192, $limit * 2), 'UTF-8');
        // At the end of cut input a code may be the start of a longer token.
        $end = strlen($input) < strlen($text) ? '[ \t\r\n]' : '(?:[ \t\r\n]|\z)';
        $text = mb_scrub($input, 'UTF-8');
        $text = preg_replace([
            '~\b([a-z][a-z0-9+.\-]*://)[^\s/@:]+:[^\s/@]*@~i',
            '~\b(Bearer|Basic|Digest|Token)\s+[^\s,;"\']+~i',
            '~(["\']?[\w.\-]*' . self::SECRET_NAME . '[\w.\-]*["\']?\s*[:=]\s*)(["\']?)[^\s"\'&,;}]+~i',
            // Hyphens excluded so UUIDs (event ids) stay readable. The first branch skips a whole error code: only
            // space, quotes, brackets or the punctuation that ends a phrase may touch it.
            '~(?<![^ \t\r\n"\'(\[])[A-Z]++(?:_[A-Z]++)++(?=["\')\]]|[.,:;!?]*' . $end . ')(*SKIP)(*FAIL)|[A-Za-z0-9_+/]{32,}={0,2}~',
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
