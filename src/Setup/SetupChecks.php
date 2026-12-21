<?php

namespace Elcreator\aFina\Setup;

use Elcreator\aFina\Connections\Connection;

/**
 * The setup checks by key, and what packages say about the setup of their connections. A package registers in its
 * service provider; nothing it registers can stop a sale, a payment or a delivery.
 */
final class SetupChecks
{
    /** @var array<string, SetupCheck> */
    private array $checks = [];

    /** @var array<string, \Closure(Connection): PackageSetup> */
    private array $described = [];

    /** @throws SetupException for a bad or taken key */
    public function add(SetupCheck $check): void
    {
        $key = $check->key();

        if (preg_match('/^[a-z][a-z0-9_]{1,31}$/D', $key) !== 1) {
            throw new SetupException('The key of a setup check is 2 to 32 lower-case letters, digits and underscores.');
        }

        if (isset($this->checks[$key])) {
            throw new SetupException("The setup check {$key} is taken.");
        }

        $this->checks[$key] = $check;
    }

    /** @return array<string, SetupCheck> in registration order */
    public function all(): array
    {
        return $this->checks;
    }

    public function get(string $key): ?SetupCheck
    {
        return $this->checks[$key] ?? null;
    }

    /**
     * What a package needs to be set up, for aFina's own checks. Asked again at every run.
     *
     * @param string $provider the provider id of its connections
     * @param \Closure(Connection): PackageSetup $describe reads stored data only, without calling the service
     */
    public function describe(string $provider, \Closure $describe): void
    {
        if (isset($this->described[$provider])) {
            throw new SetupException("The setup of {$provider} is described already.");
        }

        $this->described[$provider] = $describe;
    }

    /** Null when the package says nothing. Throws what its closure throws. */
    public function described(Connection $connection): ?PackageSetup
    {
        $describe = $this->described[$connection->provider()] ?? null;

        return $describe === null ? null : $describe($connection);
    }

    /** @return list<string> providers whose packages say something, sorted */
    public function describedProviders(): array
    {
        $providers = array_map('strval', array_keys($this->described));
        sort($providers, SORT_STRING);

        return $providers;
    }
}
