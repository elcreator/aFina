<?php

namespace Elcreator\aFina\Hooks;

use Illuminate\Container\Container;

/**
 * aFina's answer to `aCloudflare.CollectBypass`: the public webhook paths and the OAuth redirect back, which an edge must
 * never cache, challenge or put behind its WAF. Each path comes from the registered route when
 * there is one, else from its known URI, and sits under the site's base URL.
 */
final class EdgeBypass
{
    /** Route name => URI template: the Finance provider callback, the connector webhooks and the OAuth redirect back. */
    public const ROUTES = [
        'aFina.finance.webhook' => 'afina/finance/webhooks/{connection}',
        'afina.webhooks.receive' => 'afina/webhooks/{publicId}',
        'afina.oauth.callback' => 'afina/oauth/callback',
    ];

    /** Routes a provider may also call with a trailing slash (a site may 301 to that form): both paths are listed. */
    public const SLASHED = ['afina.oauth.callback'];

    /** @param string|null $baseUrl the site's base path such as `/` or `/shop/`; null reads EVO_BASE_URL */
    public function __construct(private ?string $baseUrl = null)
    {
    }

    /** @return array{paths: list<string>, cookies: list<string>, query_params: list<string>, waf_skip: true} */
    public function __invoke(mixed ...$ignored): array
    {
        $base = '/' . trim($this->baseUrl ?? self::siteBase(), '/');
        $paths = [];

        foreach (self::ROUTES as $name => $uri) {
            // Every route parameter becomes a wildcard: afina/webhooks/{publicId} -> afina/webhooks/*
            $paths[] = $path = rtrim($base, '/') . '/' . preg_replace('/\{[^}]+\}/', '*', trim(self::routeUri($name) ?? $uri, '/'));

            if (in_array($name, self::SLASHED, true)) {
                $paths[] = $path . '/';
            }
        }

        return ['paths' => $paths, 'cookies' => [], 'query_params' => [], 'waf_skip' => true];
    }

    private static function routeUri(string $name): ?string
    {
        try {
            $app = Container::getInstance();
            $routes = $app->bound('router') ? $app->make('router')->getRoutes() : null;

            if ($routes === null) {
                return null;
            }

            // Names set after a route was added are found only once the lookups are rebuilt.
            if (method_exists($routes, 'refreshNameLookups')) {
                $routes->refreshNameLookups();
            }

            $route = $routes->getByName($name);

            return $route === null ? null : (string) $route->uri();
        } catch (\Throwable) {
            return null;
        }
    }

    private static function siteBase(): string
    {
        foreach (['EVO_BASE_URL', 'MODX_BASE_URL'] as $constant) {
            if (defined($constant) && is_string(constant($constant))) {
                return constant($constant);
            }
        }

        return '/';
    }
}
