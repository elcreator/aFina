<?php

require_once __DIR__ . '/connections.php';
require_once __DIR__ . '/issuers.php';

use AfinaTests\Connections\FakeConnector;
use Elcreator\aFina\Capabilities\Capability;
use Elcreator\aFina\Capabilities\CapabilityArea;
use Elcreator\aFina\Capabilities\CapabilityDeclaration;
use Elcreator\aFina\Capabilities\CapabilityEvidence;
use Elcreator\aFina\Capabilities\CapabilityLevel;
use Elcreator\aFina\Capabilities\CapabilityNeed;
use Elcreator\aFina\Capabilities\CapabilityRegistry;
use Elcreator\aFina\Capabilities\LiveCapabilities;
use Elcreator\aFina\Capabilities\TransactionType;
use Elcreator\aFina\Delivery\DeliveryWorker;
use Elcreator\aFina\Delivery\Heartbeat;
use Elcreator\aFina\Documents\Issuers\IssuerRuleStore;
use Elcreator\aFina\Jobs\JobWorker;
use Elcreator\aFina\Setup\PackageSetup;
use Elcreator\aFina\Setup\SetupChecks;
use Elcreator\aFina\Setup\SetupHealth;
use Elcreator\aFina\Setup\SetupRow;
use Elcreator\aFina\Setup\SetupServices;
use Illuminate\Container\Container;

/** Setup check wiring, required by the setup test files: the fake ERP, its declared capabilities and no issuers. */
function afinaSetupBoot(): Container
{
    $app = afinaConnectionsBoot();
    $app->singleton(CapabilityRegistry::class);
    afinaSetupIssuers();
    SetupServices::register($app);
    afinaSetupBeat();

    return $app;
}

/** @return array<string, AfinaFakeIssuer> the installed issuing packages, with the live rules given */
function afinaSetupIssuers(array $providers = [], array $rules = []): array
{
    [, $fakes] = afinaIssuers(...$providers);
    AfinaIssuerRules::$rules = ['live' => $rules];
    Container::getInstance()->instance(IssuerRuleStore::class, afinaIssuerStore());

    return $fakes;
}

/** Both background runs report in now. */
function afinaSetupBeat(): void
{
    (new Heartbeat())->beat(DeliveryWorker::WORKER);
    (new Heartbeat())->beat(JobWorker::WORKER);
}

function afinaSetupHealth(): SetupHealth
{
    return Container::getInstance()->make(SetupHealth::class);
}

/** What the fake ERP's package says about its setup. */
function afinaSetupDescribe(PackageSetup|Closure $setup): void
{
    Container::getInstance()->make(SetupChecks::class)->describe(FakeConnector::ID, $setup instanceof Closure ? $setup : static fn () => $setup);
}

/** A line about refunds of the fake ERP's package. @param list<CapabilityNeed> $needs */
function afinaSetupLine(array $needs = [], CapabilityLevel $level = CapabilityLevel::AUTOMATED, array $override = []): Capability
{
    $claim = $level !== CapabilityLevel::UNVERIFIED;

    return new Capability(...$override + [
        'area' => CapabilityArea::ADJUSTMENT,
        'transaction' => TransactionType::REFUND,
        'level' => $level,
        'evidence' => $claim ? new CapabilityEvidence('docs/refunds.md#refunds', 'tests/Unit/RefundsTest.php::exports a refund', ['Fake 1'], '2026-12-01') : null,
        'effectiveFrom' => $claim ? '2026-01-01' : null,
        'manualRoute' => $level === CapabilityLevel::AUTOMATED ? '' : 'Write the credit note in Fake ERP.',
        'needs' => $needs,
    ]);
}

/** @param list<Capability> $lines */
function afinaSetupCapabilities(array $lines, ?Closure $live = null): void
{
    Container::getInstance()->make(CapabilityRegistry::class)->register(FakeConnector::ID, static fn () => new CapabilityDeclaration(FakeConnector::ID, 'afina/tests', 1, $lines),
        $live ?? static fn () => new LiveCapabilities());
}

/** The stored answer of a check; $scope is a connection id or an environment when several have it. */
function afinaSetupStored(string $check, string $scope = ''): SetupRow
{
    foreach (afinaSetupHealth()->rows() as $row) {
        if ($row->check === $check && in_array($scope, ['', $row->scope->connectionId, $row->scope->environment], true)) {
            return $row;
        }
    }

    throw new RuntimeException("No answer of {$check}.");
}

/** Runs the checks first. */
function afinaSetupRow(string $check, string $scope = ''): SetupRow
{
    afinaSetupHealth()->run('console');

    return afinaSetupStored($check, $scope);
}

/** @return list<string> `status:code` of the findings after a run; `passed` or `inapplicable` without any */
function afinaSetupCodes(string $check, string $scope = ''): array
{
    $row = afinaSetupRow($check, $scope);

    return $row->result->findings === [] ? [$row->status()->value] : array_map(static fn ($f) => $f->status->value . ':' . $f->code, $row->result->findings);
}
