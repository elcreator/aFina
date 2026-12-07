<?php

namespace Elcreator\aFina\SCommerce\Payments;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * The absolute URLs on this site that a hosted payment page sends the customer back to, passed to
 * the provider as `success_url` and `cancel_url` metadata. sCommerce has no storefront order page
 * of its own (its pay link only takes POST), so the shop names its pages in
 * `scommerce.return_urls`: a path or an absolute URL on the site's host, where `{identifier}`
 * becomes the order identifier. A template on another host is ignored and logged.
 */
final class ReturnUrls
{
    public const PLACEHOLDER = '{identifier}';

    public const DEFAULTS = [
        'success' => '?order={identifier}&payment=success',
        'cancel' => '?order={identifier}&payment=cancel',
    ];

    /**
     * Both are read on each call, so a configuration change applies without a restart.
     *
     * @param \Closure(): array{success?: string, cancel?: string} $templates empty values use DEFAULTS
     * @param \Closure(): string $siteUrl the site's absolute base URL, '' when unknown
     */
    public function __construct(
        private \Closure $templates,
        private \Closure $siteUrl,
        private LoggerInterface $logger = new NullLogger(),
    ) {
    }

    /** @return array{success_url?: string, cancel_url?: string} nothing when the site URL is not an absolute http(s) URL */
    public function for(string $identifier): array
    {
        try {
            $base = trim((string) ($this->siteUrl)());
            $templates = (array) ($this->templates)();
        } catch (\Throwable) {
            $base = '';
            $templates = [];
        }

        $site = self::origin($base);

        if ($site === null) {
            $this->logger->warning('aFina: no absolute site URL, so payments get no return URLs.');

            return [];
        }

        $out = [];

        foreach (self::DEFAULTS as $kind => $default) {
            $template = is_string($templates[$kind] ?? null) ? trim($templates[$kind]) : '';

            if ($template !== '' && !self::sameSite($template, $site)) {
                $this->logger->warning('aFina: a payment return URL is not on this site; the default is used.', ['return_url' => $kind]);
                $template = '';
            }

            $url = str_replace(self::PLACEHOLDER, rawurlencode($identifier), $template === '' ? $default : $template);
            $out[$kind . '_url'] = self::origin($url) !== null ? $url : rtrim($base, '/') . '/' . ltrim($url, '/');
        }

        return $out;
    }

    /** A relative path, or an absolute URL whose scheme, host and port are the site's. */
    private static function sameSite(string $template, string $site): bool
    {
        if (preg_match('~^[a-z][a-z0-9+.-]*:|^//|\\\\~i', $template) !== 1) {
            return true;
        }

        return self::origin($template) === $site;
    }

    /** `scheme://host[:port]` of an absolute http(s) URL, lowercased; null for anything else. */
    private static function origin(string $url): ?string
    {
        $parts = parse_url($url);

        if (!is_array($parts) || !isset($parts['scheme'], $parts['host']) || !in_array(strtolower($parts['scheme']), ['http', 'https'], true)
            || isset($parts['user']) || preg_match('/\s/', $url) === 1) {
            return null;
        }

        return strtolower($parts['scheme'] . '://' . $parts['host']) . (isset($parts['port']) ? ':' . $parts['port'] : '');
    }
}
