<?php

namespace Elcreator\aFina\Review;

use Elcreator\aFina\Delivery\Remedy;
use Elcreator\aFina\Security\SecretMask;

/** A link shown with a review: a page of the service, or a tab of the aFina module. It only opens a page. */
final readonly class ReviewLink
{
    private const MAX_BYTES = 2000;

    /**
     * @param string $label a translation key of the package or plain text
     * @param string $url an http(s) address without credentials, or `?tab=mappings&connection=...` for the aFina module
     */
    public function __construct(public string $label, public string $url)
    {
        $parts = parse_url($url);
        $safe = $url !== '' && strlen($url) <= self::MAX_BYTES && preg_match('/[\x00-\x20\x7F"<>\\\\]/', $url) !== 1 && is_array($parts) && !isset($parts['user']) && !isset($parts['pass'])
            && !self::namesSecret($parts['query'] ?? '') && !self::namesSecret($parts['fragment'] ?? '');

        if (trim($label) === '' || !$safe || !(str_starts_with($url, '?tab=') || (in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true) && ($parts['host'] ?? '') !== ''))) {
            throw new \InvalidArgumentException('A review link has a label and an http(s) address without credentials, or a page of the module as ?tab=...');
        }
    }

    private static function namesSecret(string $query): bool
    {
        parse_str((string) preg_replace('/^[^?]*\?/', '', $query), $values);

        return array_filter(array_keys($values), static fn (string|int $key) => SecretMask::isSecretName((string) $key)) !== [];
    }

    /** @return array{label: string, url: string} */
    public function toArray(): array
    {
        return ['label' => Remedy::shown($this->label, 200), 'url' => $this->url];
    }
}
