<?php

namespace Elcreator\aFina\Connectors;

use Elcreator\aFina\Connections\ConnectionException;
use Elcreator\aFina\Connections\ConnectionRepository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Str;

/**
 * Tells which mapping domains hold accounting decisions ({@see DeclaresDecisionDomains}), which only people take.
 *
 * The database may find a mapping by another spelling of its domain: many MySQL and MariaDB collations ignore case, accents,
 * trailing spaces and invisible characters. So names are compared without case and spaces, and where a connector declares
 * decisions, a name that is not printable ASCII, or longer than the column, counts as one.
 */
final class DecisionDomains
{
    /** Width of `afina_mappings.domain`; a database that is not strict cuts a longer name to it. */
    private const MAX_LENGTH = 64;

    public function __construct(private Container $app)
    {
    }

    /** @param string $connectionId empty for a default mapping, which every connector may read */
    public function has(string $connectionId, string $domain): bool
    {
        $registry = $this->app->make(ConnectorRegistry::class);
        $provider = $this->provider($connectionId);
        // Without a connector to ask, the domain counts as a decision when any connector says so.
        $manifests = $provider !== null && $registry->has($provider) ? [$registry->get($provider)] : $registry->all();

        foreach ($manifests as $manifest) {
            $declared = is_subclass_of($manifest->connectorClass, DeclaresDecisionDomains::class) ? $manifest->connectorClass::decisionDomains() : [];

            if ($declared !== [] && (!self::plain($domain) || in_array(self::fold($domain), array_map(self::fold(...), $declared), true))) {
                return true;
            }
        }

        return false;
    }

    public static function refusal(string $domain): string
    {
        return "A mapping of the domain {$domain} is an accounting decision, which only a person takes: the owner saves or deletes it in the manager.";
    }

    private static function plain(string $domain): bool
    {
        return strlen($domain) <= self::MAX_LENGTH && preg_match('/^[\x20-\x7E]*$/D', $domain) === 1;
    }

    private static function fold(string $domain): string
    {
        return strtolower((string) preg_replace('/\s+/', '', Str::ascii($domain)));
    }

    private function provider(string $connectionId): ?string
    {
        try {
            return $connectionId === '' ? null : $this->app->make(ConnectionRepository::class)->get($connectionId)->provider();
        } catch (ConnectionException) {
            return null;
        }
    }
}
