<?php

namespace Elcreator\aFina\Setup\Checks;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Setup\PackageSetup;
use Elcreator\aFina\Setup\SetupChecks;
use Elcreator\aFina\Setup\SetupFinding;
use Elcreator\aFina\Setup\SetupBasis;
use Elcreator\aFina\Setup\SetupResult;
use Elcreator\aFina\Setup\SetupRole;
use Elcreator\aFina\Setup\SetupScope;
use Elcreator\aFina\Setup\SetupTarget;

/** A check asked for each connection; one that is switched off has nothing to check. */
abstract class ConnectionKernelCheck extends KernelCheck
{
    public function scopes(): array
    {
        return array_map(SetupScope::connection(...), $this->app->make(ConnectionRepository::class)->list());
    }

    public function run(SetupScope $scope): SetupResult
    {
        $connection = $this->app->make(ConnectionRepository::class)->get($scope->connectionId);

        return $connection->status() === 'disabled' ? SetupResult::inapplicable('aFina::setup.none_disabled') : $this->inspect($connection);
    }

    abstract protected function inspect(Connection $connection): SetupResult;

    /** What a service's answer on this connection is: a test environment talks to a test service, a simulation of the live one. */
    protected static function basis(Connection $connection): SetupBasis
    {
        return $connection->environment() === 'live' ? SetupBasis::SERVICE : SetupBasis::SIMULATION;
    }

    /**
     * What the package says, or why that is not known.
     *
     * @param string $part the PackageSetup property asked for
     * @param string $code of the finding for a package that does not say it
     * @return array{0: ?PackageSetup, 1: ?SetupFinding} exactly one of them
     */
    protected function described(Connection $connection, string $part, string $code): array
    {
        try {
            $setup = $this->app->make(SetupChecks::class)->described($connection);
        } catch (\Throwable $e) {
            return [null, $this->unknown('package_failed', ['provider' => $connection->provider(), 'error' => (new \ReflectionClass($e))->getShortName()], null, SetupRole::DEVELOPER)];
        }

        return $setup?->{$part} === null
            ? [null, $this->unknown($code, ['provider' => $connection->provider()], null, SetupRole::DEVELOPER)]
            : [$setup, null];
    }

    protected static function edit(Connection $connection): SetupTarget
    {
        return SetupTarget::tab('connections', ['edit' => $connection->id()]);
    }
}
