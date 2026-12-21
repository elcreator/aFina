<?php

namespace Elcreator\aFina\Setup\Checks;

use Elcreator\aFina\Capabilities\Capability;
use Elcreator\aFina\Capabilities\CapabilityNeed;
use Elcreator\aFina\Capabilities\TransactionType;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Setup\SetupFinding;
use Elcreator\aFina\Setup\SetupResult;
use Elcreator\aFina\Setup\SetupRole;
use Elcreator\aFina\Setup\SetupStatus;

/** Accounting work a package offers and a setting of the connection keeps off. Refunds have their own check. */
final class FeaturesCheck extends CapabilityKernelCheck
{
    public function key(): string
    {
        return 'features';
    }

    protected function inspect(Connection $connection): SetupResult
    {
        if (($undeclared = $this->undeclared($connection)) !== null) {
            return SetupResult::of([$undeclared]);
        }

        $answers = $this->answers($connection, static fn (Capability $c) => $c->transaction !== TransactionType::REFUND && self::depends($c, CapabilityNeed::SETTING), $unmatched);
        $findings = $unmatched ? [$this->unmatched($connection)] : [];

        if ($answers === []) {
            return $unmatched ? SetupResult::of($findings) : SetupResult::inapplicable('aFina::setup.none_features');
        }

        foreach (self::needs($answers, 'unmet', CapabilityNeed::SETTING) as $need) {
            $findings[] = new SetupFinding(SetupStatus::ATTENTION, 'feature_off', 'aFina::setup.feature_off', 'aFina::setup.affects_features', true, SetupRole::MANAGER,
                $need->remedy, $this->settingTarget($connection, $need), ['need' => $need->key]);
        }

        $unknown = self::needs($answers, 'unknown', CapabilityNeed::SETTING);
        $unknown === [] || $findings[] = $this->unknown('feature_unknown', ['settings' => self::few(array_map('strval', array_keys($unknown)))], self::edit($connection));

        return SetupResult::of($findings, 'aFina::setup.ok_features');
    }
}
