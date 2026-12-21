<?php

namespace Elcreator\aFina\Setup\Checks;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Setup\SetupScope;
use Elcreator\aFina\Setup\SetupTarget;

/** A check asked once for live orders and for every other environment that has a connection in use. */
abstract class EnvironmentKernelCheck extends KernelCheck
{
    public function scopes(): array
    {
        $used = array_map(static fn (Connection $c) => $c->environment(), $this->enabled());

        return array_map(SetupScope::environment(...), array_values(array_unique(['live', ...$used])));
    }

    /** @return list<Connection> all but those switched off */
    protected function enabled(): array
    {
        return array_values(array_filter($this->app->make(ConnectionRepository::class)->list(), static fn (Connection $c) => $c->status() !== 'disabled'));
    }

    protected static function tab(string $environment): SetupTarget
    {
        return SetupTarget::tab('issuers', ['environment' => $environment]);
    }
}
