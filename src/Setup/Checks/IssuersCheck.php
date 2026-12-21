<?php

namespace Elcreator\aFina\Setup\Checks;

use Elcreator\aFina\Documents\Issuers\IssuerReadiness;
use Elcreator\aFina\Documents\Issuers\IssuerRuleCheck;
use Elcreator\aFina\Documents\Issuers\IssuerRuleStore;
use Elcreator\aFina\Setup\SetupResult;
use Elcreator\aFina\Setup\SetupScope;
use Elcreator\aFina\Setup\SetupStatus;

/** Whether every new order finds one service that issues its invoice. */
final class IssuersCheck extends EnvironmentKernelCheck
{
    public function key(): string
    {
        return 'issuers';
    }

    public function run(SetupScope $scope): SetupResult
    {
        $environment = $scope->environment;
        $readiness = $this->app->make(IssuerReadiness::class);
        $services = $readiness->services($environment);

        if (array_filter($services, static fn (array $s) => $s['connected'] !== false) === []) {
            return SetupResult::inapplicable($services === [] ? 'aFina::setup.none_issuers' : 'aFina::setup.none_issuers_connected');
        }

        $tab = self::tab($environment);
        $findings = [];
        $silent = array_column(array_filter($services, static fn (array $s) => $s['connected'] === null), 'label');
        $silent === [] || $findings[] = $this->unknown('issuer_silent', ['services' => self::few($silent)], $tab);
        $problem = $readiness->problem($environment);

        if ($problem !== null) {
            return SetupResult::of([...$findings, $this->finding(SetupStatus::BLOCKED, 'issuer_rules_' . $problem, false, [], $tab)]);
        }

        $rules = $this->app->make(IssuerRuleStore::class)->rules($environment)->rules;
        $off = array_column(array_filter($services, static fn (array $s) => $s['connected'] === false), 'label', 'provider');
        $named = array_intersect_key($off, array_flip(array_column($rules, 'provider')));
        $named === [] || $findings[] = $this->finding(SetupStatus::ATTENTION, 'issuer_rule_off', true, ['services' => self::few(array_values($named))], $tab);
        $gaps = $rules === [] ? [] : IssuerRuleCheck::gaps($rules, false);

        if ($gaps === null) {
            $findings[] = $this->unknown('issuer_gaps_unknown', [], $tab);
        } elseif ($gaps !== []) {
            $findings[] = $this->finding(SetupStatus::ATTENTION, 'issuer_gaps', true, [], $tab);
        }

        return SetupResult::of($findings, 'aFina::setup.ok_issuers');
    }
}
