<?php

namespace Elcreator\aFina\Setup\Checks;

use Elcreator\aFina\Capabilities\Capability;
use Elcreator\aFina\Capabilities\CapabilityArea;
use Elcreator\aFina\Capabilities\CapabilityLevel;
use Elcreator\aFina\Capabilities\CapabilityNeed;
use Elcreator\aFina\Capabilities\CapabilityReason;
use Elcreator\aFina\Capabilities\TransactionType;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Setup\SetupFinding;
use Elcreator\aFina\Setup\SetupResult;
use Elcreator\aFina\Setup\SetupRole;
use Elcreator\aFina\Setup\SetupStatus;
use Elcreator\aFina\Setup\SetupTarget;

/** What happens to a refund: the money at a payment provider, the correction in an accounting service. */
final class RefundsCheck extends CapabilityKernelCheck
{
    public function key(): string
    {
        return 'refunds';
    }

    protected function inspect(Connection $connection): SetupResult
    {
        if (($undeclared = $this->undeclared($connection)) !== null) {
            return SetupResult::of([$undeclared]);
        }

        $area = $connection->type() === 'payment' ? CapabilityArea::PAYMENT : CapabilityArea::ADJUSTMENT;
        $answers = $this->answers($connection, static fn (Capability $c) => $c->area === $area && $c->transaction === TransactionType::REFUND, $unmatched);

        if ($answers === []) {
            return SetupResult::of([$unmatched ? $this->unmatched($connection) : $this->unknown('refunds_undeclared', ['provider' => $connection->provider()], null, SetupRole::ACCOUNTANT)]);
        }

        $findings = [];

        foreach (self::needs($answers, 'unmet', CapabilityNeed::SETTING) as $need) {
            $findings[] = $this->gap('refunds_off', $need, $this->settingTarget($connection, $need));
        }

        foreach (self::needs($answers, 'unmet', CapabilityNeed::PERMISSION) as $need) {
            $findings[] = $this->gap('refunds_refused', $need, self::edit($connection));
        }

        if ($findings !== []) {
            return SetupResult::of($findings);
        }

        if ($unmatched) {
            return SetupResult::of([$this->unmatched($connection)]);
        }

        // The lines of single countries answer only for a seller there, and aFina does not know where the seller is.
        $countries = array_values(array_filter(array_map(static fn ($a) => $a->capability->jurisdiction, $answers)));

        if ($countries !== []) {
            return SetupResult::of([$this->unknown('refunds_country', ['countries' => self::few($countries)], null, SetupRole::ACCOUNTANT)]);
        }

        $answer = $answers[0];

        return match (true) {
            $answer->reason === CapabilityReason::CONNECTION_INACTIVE => SetupResult::of([$this->unknown('refunds_inactive', [], self::edit($connection))]),
            $answer->level === CapabilityLevel::AUTOMATED => SetupResult::of([], 'aFina::setup.ok_refunds', $answer->permissionsCheckedAt, [], $answer->permissionsCheckedAt === null ? null : self::basis($connection)),
            // A person has a part in every refund; that is how it works, not a gap of the setup.
            $answer->level === CapabilityLevel::ASSISTED => SetupResult::of([], $answer->manualRoute, $answer->permissionsCheckedAt, [], $answer->permissionsCheckedAt === null ? null : self::basis($connection)),
            $answer->level === CapabilityLevel::UNVERIFIED => SetupResult::of([$this->route(SetupStatus::UNKNOWN, 'refunds_unverified', $answer->manualRoute)]),
            default => SetupResult::of([$this->route(SetupStatus::ATTENTION, 'refunds_manual', $answer->manualRoute)]),
        };
    }

    private function gap(string $code, CapabilityNeed $need, SetupTarget $target): SetupFinding
    {
        return new SetupFinding(SetupStatus::ATTENTION, $code, "aFina::setup.{$code}", 'aFina::setup.affects_refunds', true, SetupRole::MANAGER, $need->remedy, $target, ['need' => $need->key]);
    }

    private function route(SetupStatus $status, string $code, string $route): SetupFinding
    {
        return new SetupFinding($status, $code, "aFina::setup.{$code}", 'aFina::setup.affects_refunds', $status === SetupStatus::UNKNOWN ? null : true, SetupRole::ACCOUNTANT, $route);
    }
}
