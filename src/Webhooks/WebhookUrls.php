<?php

namespace Elcreator\aFina\Webhooks;

use Elcreator\aFina\Connections\ConnectionInterface;
use Elcreator\aFina\Connections\HasPublicId;

/**
 * Absolute webhook URLs of a connection on this site, for providers that send their callback URL with
 * each request. Null when the connection has no public id or the site URL is not an absolute http(s)
 * URL: the provider then refuses or goes without, it never sends a relative URL.
 */
final class WebhookUrls
{
    /** @param \Closure(): string $siteUrl the site's absolute base URL, '' when unknown; read on each call */
    public function __construct(private \Closure $siteUrl)
    {
    }

    /** The connector intake, `afina/webhooks/{publicId}`. */
    public function connector(ConnectionInterface $connection): ?string
    {
        return $this->forRoute(ConnectorWebhookIntake::ROUTE, $connection);
    }

    /** `$route` is a URI template whose one `{…}` parameter is the connection's public id. */
    public function forRoute(string $route, ConnectionInterface $connection): ?string
    {
        $publicId = $connection instanceof HasPublicId ? $connection->publicId() : '';
        $base = $this->base();

        if ($publicId === '' || $base === null) {
            return null;
        }

        return $base . '/' . ltrim((string) preg_replace('/\{[^}]+\}/', rawurlencode($publicId), $route, 1), '/');
    }

    /** The site URL without a trailing slash, or null when it is not an absolute http(s) URL. */
    private function base(): ?string
    {
        try {
            $url = trim((string) ($this->siteUrl)());
        } catch (\Throwable) {
            return null;
        }

        $parts = parse_url($url);

        if (!is_array($parts) || !isset($parts['scheme'], $parts['host']) || !in_array(strtolower($parts['scheme']), ['http', 'https'], true)
            || isset($parts['user']) || isset($parts['query']) || isset($parts['fragment']) || preg_match('/\s/', $url) === 1) {
            return null;
        }

        return rtrim($url, '/');
    }
}
