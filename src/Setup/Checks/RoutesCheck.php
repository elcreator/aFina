<?php

namespace Elcreator\aFina\Setup\Checks;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Documents\Issuers\IssuerReadiness;
use Elcreator\aFina\Documents\Issuers\IssuerRuleCheck;
use Elcreator\aFina\Documents\Issuers\IssuerRuleStore;
use Elcreator\aFina\Setup\SetupChecks;
use Elcreator\aFina\Setup\SetupFinding;
use Elcreator\aFina\Setup\SetupResult;
use Elcreator\aFina\Setup\SetupRole;
use Elcreator\aFina\Setup\SetupScope;
use Elcreator\aFina\Setup\SetupStatus;
use Elcreator\aFina\Setup\SetupTarget;

/** Whether one order can reach two accounts of the same service, and whether the rules between services overlap. */
final class RoutesCheck extends EnvironmentKernelCheck
{
    public function key(): string
    {
        return 'routes';
    }

    public function run(SetupScope $scope): SetupResult
    {
        $services = array_column($this->app->make(IssuerReadiness::class)->services($scope->environment), 'label', 'provider');
        $accounts = [];

        foreach ($this->enabled() as $connection) {
            if ($connection->environment() === $scope->environment && isset($services[$connection->provider()])) {
                $accounts[$connection->provider()][] = $connection;
            }
        }

        if ($accounts === []) {
            return SetupResult::inapplicable('aFina::setup.none_routes');
        }

        $findings = [];

        foreach ($accounts as $provider => $connections) {
            $finding = count($connections) < 2 ? null : $this->accounts($services[$provider], $connections);
            $finding === null || $findings[] = $finding;
        }

        $tab = self::tab($scope->environment);
        $rules = $this->app->make(IssuerRuleStore::class)->rules($scope->environment);
        // With one wrong rule none of them is read.
        $rules->errors === [] || $findings[] = $this->unknown('routes_rules_invalid', [], $tab);
        $unreached = IssuerRuleCheck::unreached($rules->rules);
        $unchecked = array_keys($unreached, IssuerRuleCheck::UNCHECKED, true);
        $unused = array_values(array_diff(array_keys($unreached), $unchecked));
        $numbers = static fn (array $rules) => self::few(array_map(static fn (int $i) => (string) ($i + 1), $rules));
        $unused === [] || $findings[] = $this->finding(SetupStatus::ATTENTION, 'routes_unused', true, ['rules' => $numbers($unused)], $tab);
        $unchecked === [] || $findings[] = $this->unknown('routes_unchecked', ['rules' => $numbers($unchecked)], $tab);

        return SetupResult::of($findings, 'aFina::setup.ok_routes');
    }

    /** @param non-empty-list<Connection> $connections of one provider */
    private function accounts(string $service, array $connections): ?SetupFinding
    {
        $answers = [];

        foreach ($connections as $connection) {
            try {
                $answers[] = $this->app->make(SetupChecks::class)->described($connection)?->oneRoute;
            } catch (\Throwable) {
                $answers[] = null;
            }
        }

        $params = ['service' => $service, 'accounts' => self::few(array_map(static fn (Connection $c) => $c->accountKey(), $connections))];
        $target = SetupTarget::tab('connections');

        return match (true) {
            in_array(false, $answers, true) => $this->finding(SetupStatus::ATTENTION, 'routes_double', true, $params, $target),
            in_array(null, $answers, true) => $this->unknown('routes_silent', $params, $target, SetupRole::DEVELOPER),
            default => null,
        };
    }
}
