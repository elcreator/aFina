<?php

namespace Elcreator\aFina\Review;

use Elcreator\aFina\Delivery\Remedy;
use Elcreator\aFina\Manager\ModuleController;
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

    /**
     * A screen of the aFina module, by what aFina knows of it: for a notice, which takes no other link.
     *
     * @param string $tab one of ModuleController::TABS
     * @param array<string, string|int> $filters of that tab (ModuleController::FILTERS), such as `number` of `documents`
     * @param string $anchor the part of the page, such as `correction-<id>`
     */
    public static function screen(string $label, string $tab, array $filters = [], string $anchor = ''): self
    {
        $link = new self($label, '?' . http_build_query(['tab' => $tab] + $filters, '', '&', PHP_QUERY_RFC3986) . ($anchor === '' ? '' : '#' . $anchor));

        return $link->isScreen() ? $link : throw new \InvalidArgumentException("aFina has no screen {$tab} with these filters, or the anchor is none.");
    }

    /** Whether it opens a tab aFina itself has, with filters of that tab only. */
    public function isScreen(): bool
    {
        if (!str_starts_with($this->url, '?tab=')) {
            return false;
        }

        [$query, $anchor] = explode('#', substr($this->url, 1), 2) + [1 => null];
        parse_str($query, $filters);
        $tab = $filters['tab'];
        unset($filters['tab']);

        return is_string($tab) && in_array($tab, ModuleController::TABS, true) && ($anchor === null || preg_match('/^[A-Za-z][A-Za-z0-9_.:-]{0,190}$/D', $anchor) === 1)
            && array_diff(array_keys($filters), ModuleController::FILTERS[$tab]) === []
            && array_filter($filters, static fn (mixed $value) => !is_string($value) || mb_strlen($value) > ModuleController::MAX_FILTER) === [];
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
