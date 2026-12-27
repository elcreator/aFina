<?php

namespace Elcreator\aFina\BuyerMail;

/**
 * The text of an e-mail with placeholders as Brevo writes them, `{{ params.INVOICE_NUMBER }}`, and parts that are left
 * out when a value is missing, `{% if params.PAID %}...{% endif %}`. There is nothing else: no else, no nesting, no code.
 */
final class MailTemplate
{
    /** The values of each purpose. */
    public const PARAMS = [
        BuyerMail::INVOICE => ['INVOICE_NUMBER', 'ORDER_NUMBER', 'CUSTOMER_NAME', 'SHOP_NAME', 'TOTAL', 'ISSUE_DATE', 'DUE_DATE', 'DOCUMENT_URL'],
        BuyerMail::PROFORMA => ['PROFORMA_NUMBER', 'ORDER_NUMBER', 'CUSTOMER_NAME', 'SHOP_NAME', 'TOTAL', 'ISSUE_DATE', 'DUE_DATE', 'DOCUMENT_URL'],
        BuyerMail::CORRECTION => ['CORRECTION_NUMBER', 'INVOICE_NUMBER', 'ORDER_NUMBER', 'CUSTOMER_NAME', 'SHOP_NAME', 'TOTAL', 'ISSUE_DATE', 'DOCUMENT_URL'],
        BuyerMail::PAYMENT_THANKS => ['ORDER_NUMBER', 'CUSTOMER_NAME', 'SHOP_NAME'],
    ];

    /** Known only as true or false, for `{% if %}`. */
    public const FLAGS = [
        BuyerMail::INVOICE => ['PAID', 'ATTACHED'],
        BuyerMail::PROFORMA => ['ATTACHED'],
        BuyerMail::CORRECTION => ['ATTACHED'],
        BuyerMail::PAYMENT_THANKS => [],
    ];

    // Editors put a hard space where they like.
    private const GAP = '(?:\s|&nbsp;|\xC2\xA0)*';
    private const TAG = '~(\{%' . self::GAP . 'if(?:\s|&nbsp;|\xC2\xA0)' . self::GAP . 'params\.[A-Z_]+' . self::GAP . '%\}|\{%' . self::GAP . 'endif' . self::GAP . '%\}|\{\{'
        . self::GAP . 'params\.[A-Z_]+' . self::GAP . '\}\})~';

    /** The text with placeholders an editor encoded inside a link put right. */
    public static function normalized(string $text): string
    {
        return (string) preg_replace('~%7B%7B(?:%20|\s)*params\.([A-Z_]+)(?:%20|\s)*%7D%7D~i', '{{ params.$1 }}', $text);
    }

    /** What is wrong with the text, in English; null when it can be used. */
    public static function problem(string $purpose, string $text): ?string
    {
        $open = false;

        foreach (self::parts($text) as [$type, $value]) {
            if ($type === 'text') {
                if (preg_match('/\{\{|\{%|%\}|\{!!|<\?|%7B%7B/i', $value, $m) === 1) {
                    return "It has `{$m[0]}` outside of a placeholder. Write {{ params.NAME }} or {% if params.NAME %}...{% endif %}; code does not run.";
                }
            } elseif ($type === 'endif') {
                if (!$open) {
                    return '{% endif %} has no {% if %} before it.';
                }

                $open = false;
            } else {
                $known = [...self::PARAMS[$purpose], ...($type === 'if' ? self::FLAGS[$purpose] : [])];

                if (!in_array($value, $known, true)) {
                    return "params.{$value} is not known here. Known: " . implode(', ', $known) . '.';
                }

                if ($type === 'if') {
                    if ($open) {
                        return 'An {% if %} cannot be inside another one.';
                    }

                    $open = true;
                }
            }
        }

        return $open ? 'An {% if %} has no {% endif %}.' : null;
    }

    /**
     * @param array<string, string|bool> $params
     * @param bool $html escape the values for HTML; false for a subject, which becomes one line
     */
    public static function render(string $text, array $params, bool $html): string
    {
        $out = '';
        $shown = true;

        foreach (self::parts($text) as [$type, $value]) {
            if ($type === 'if') {
                $shown = !in_array($params[$value] ?? '', ['', false], true);
            } elseif ($type === 'endif') {
                $shown = true;
            } elseif ($shown) {
                $param = $type === 'value' ? (string) ($params[$value] ?? '') : $value;
                $out .= $type === 'value' && $html ? htmlspecialchars($param, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8') : $param;
            }
        }

        return $html ? $out : trim((string) preg_replace('/[\s\x00-\x1F\x7F]+/', ' ', $out));
    }

    /** The HTML as plain text, for the alternative part of the e-mail; links keep their address. */
    public static function plain(string $html): string
    {
        $html = (string) preg_replace('~<(style|script|head|title)\b.*?</\1\s*>|<!--.*?-->~is', '', $html);
        $html = (string) preg_replace('/\s+/', ' ', $html);
        $html = (string) preg_replace_callback('~<a\b[^>]*?\bhref\s*=\s*(["\'])(.*?)\1[^>]*>(.*?)</a\s*>~is',
            static fn (array $m) => trim(strip_tags($m[3])) === $m[2] ? $m[2] : "{$m[3]} ({$m[2]})", $html);
        $html = (string) preg_replace('~<br\b[^>]*>|</(?:p|div|h[1-6]|li|tr|table)\s*>~i', "\n", $html);
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim((string) preg_replace(['/[ \t]*\n[ \t]*/', '/\n{3,}/'], ["\n", "\n\n"], $text));
    }

    /** @return list<array{0: string, 1: string}> text, value or if with its name, or endif */
    private static function parts(string $text): array
    {
        $parts = [];

        // A text PCRE gives up on stays one part, which problem() refuses.
        foreach (preg_split(self::TAG, $text, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$text] as $i => $part) {
            if ($i % 2 === 0) {
                $parts[] = ['text', $part];
            } elseif (preg_match('/params\.([A-Z_]+)/', $part, $m) === 1) {
                $parts[] = [str_starts_with($part, '{%') ? 'if' : 'value', $m[1]];
            } else {
                $parts[] = ['endif', ''];
            }
        }

        return $parts;
    }
}
