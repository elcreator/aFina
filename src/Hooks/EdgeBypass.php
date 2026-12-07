<?php

namespace Elcreator\aFina\Hooks;

use Illuminate\Container\Container;

/**
 * aFina's answer to `aCloudflare.CollectBypass`: the public webhook paths, which an edge must
 * never cache, challenge or put behind its WAF. Each path comes from the registered route when
 * there is one, else from its known URI, and sits under the site's base URL.
 */
final class EdgeBypass
{
    /** Route name => URI template: the Finance provider callback and the connector webhooks. */
    public const ROUTES = [
        'aFina.finance.webhook' => 'afina/finance/webhooks/{connection}',
        'afina.webhooks.receive' => 'afina/webhooks/{publicId}',
    ];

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
            $paths[] = rtrim($base, '/') . '/' . preg_replace('/\{[^}]+\}/', '*', trim(self::routeUri($name) ?? $uri, '/'));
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
