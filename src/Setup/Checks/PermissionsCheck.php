<?php

namespace Elcreator\aFina\Setup\Checks;

use Carbon\Carbon;
use Elcreator\aFina\Capabilities\Capability;
use Elcreator\aFina\Capabilities\CapabilityNeed;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Setup\SetupFinding;
use Elcreator\aFina\Setup\SetupResult;
use Elcreator\aFina\Setup\SetupRole;
use Elcreator\aFina\Setup\SetupStatus;

/** Whether the service granted what the package's accounting work needs. */
final class PermissionsCheck extends CapabilityKernelCheck
{
    public function key(): string
    {
        return 'permissions';
    }

    protected function inspect(Connection $connection): SetupResult
    {
        $edit = self::edit($connection);

        if ($connection->status() === 'needs_reauth') {
            return SetupResult::of([$this->finding(SetupStatus::BLOCKED, 'permissions_expired', false, [], $edit)]);
        }

        if (($undeclared = $this->undeclared($connection)) !== null) {
            return SetupResult::of([$undeclared]);
        }

        $answers = $this->answers($connection, static fn (Capability $c) => self::depends($c, CapabilityNeed::PERMISSION), $unmatched);
        $findings = $unmatched ? [$this->unmatched($connection)] : [];

        if ($answers === []) {
            return $unmatched ? SetupResult::of($findings) : SetupResult::inapplicable('aFina::setup.none_permissions');
        }

        foreach (self::needs($answers, 'unmet', CapabilityNeed::PERMISSION) as $need) {
            $findings[] = new SetupFinding(SetupStatus::BLOCKED, 'permission_missing', 'aFina::setup.permission_missing', 'aFina::setup.affects_permissions', false, SetupRole::MANAGER,
                $need->remedy, $edit, ['permission' => $need->key]);
        }

        $unknown = self::needs($answers, 'unknown', CapabilityNeed::PERMISSION);
        $at = $answers[0]->permissionsCheckedAt;
        $days = $this->setting('evidence_days', 30);

        if ($unknown !== []) {
            $findings[] = $this->unknown('permission_unknown', ['permissions' => self::few(array_map('strval', array_keys($unknown)))], $edit);
        } elseif ($at === null) {
            $findings[] = $this->unknown('permissions_undated', [], $edit);
        } elseif ($at < Carbon::now()->subDays($days)) {
            $findings[] = $this->unknown('permissions_old', ['days' => $days], $edit);
        }

        return SetupResult::of($findings, 'aFina::setup.ok_permissions', $at, [], $at === null ? null : self::basis($connection));
    }
}
