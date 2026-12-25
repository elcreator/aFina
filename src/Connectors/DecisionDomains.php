<?php

namespace Elcreator\aFina\Connectors;

use Elcreator\aFina\Connections\ConnectionException;
use Elcreator\aFina\Connections\ConnectionRepository;
use Illuminate\Contracts\Container\Container;

/** Tells which mapping domains hold accounting decisions ({@see DeclaresDecisionDomains}), which only people take. */
final class DecisionDomains
{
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
            if (is_subclass_of($manifest->connectorClass, DeclaresDecisionDomains::class) && in_array(trim($domain), $manifest->connectorClass::decisionDomains(), true)) {
                return true;
            }
        }

        return false;
    }

    public static function refusal(string $domain): string
    {
        return "A mapping of the domain {$domain} is an accounting decision, which only a person takes: the owner saves or deletes it in the manager.";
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
