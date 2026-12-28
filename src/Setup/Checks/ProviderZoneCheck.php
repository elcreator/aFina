<?php

namespace Elcreator\aFina\Setup\Checks;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Connections\ConnectionSources;
use Elcreator\aFina\Connections\ProviderZone;
use Elcreator\aFina\Setup\SetupResult;
use Elcreator\aFina\Setup\SetupScope;
use Elcreator\aFina\Setup\SetupStatus;

/** Whether a connection names the time zone its service works in. Asked only where the package declares ProviderZone. */
final class ProviderZoneCheck extends ConnectionKernelCheck
{
    public function key(): string
    {
        return 'time_zone';
    }

    public function scopes(): array
    {
        $declared = [];

        foreach ($this->app->make(ConnectionSources::class)->schemas() as $schema) {
            $declared[$schema->provider] = ProviderZone::declaredBy($schema);
        }

        return array_values(array_map(SetupScope::connection(...), array_filter($this->app->make(ConnectionRepository::class)->list(),
            static fn (Connection $c) => $declared[$c->provider()] ?? false)));
    }

    protected function inspect(Connection $connection): SetupResult
    {
        $zone = ProviderZone::of($connection->config());

        return $zone === null
            ? SetupResult::of([$this->finding(SetupStatus::ATTENTION, 'time_zone_missing', true, [], self::edit($connection))])
            : SetupResult::of([], 'aFina::setup.ok_time_zone', params: ['zone' => $zone]);
    }
}
