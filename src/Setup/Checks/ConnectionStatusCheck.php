<?php

namespace Elcreator\aFina\Setup\Checks;

use Carbon\Carbon;
use Elcreator\aFina\Connections\CheckOutcome;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionChecks;
use Elcreator\aFina\Security\Crypt;
use Elcreator\aFina\Setup\SetupBasis;
use Elcreator\aFina\Setup\SetupResult;
use Elcreator\aFina\Setup\SetupRole;
use Elcreator\aFina\Setup\SetupStatus;

/** Whether the service took the connection as it is set up now, and how long ago that was seen. */
final class ConnectionStatusCheck extends ConnectionKernelCheck
{
    /** Findings by the status of the connection. */
    private const BAD = [
        'pending_auth' => [SetupStatus::BLOCKED, 'connection_pending'],
        'needs_reauth' => [SetupStatus::BLOCKED, 'connection_reauth'],
        'error' => [SetupStatus::BLOCKED, 'connection_error'],
        'paused' => [SetupStatus::BLOCKED, 'connection_paused'],
        'degraded' => [SetupStatus::ATTENTION, 'connection_degraded'],
    ];

    public function key(): string
    {
        return 'connection';
    }

    protected function inspect(Connection $connection): SetupResult
    {
        $findings = [];
        $edit = self::edit($connection);
        $checks = $this->app->make(ConnectionChecks::class);
        $check = $checks->evidence($connection);
        $at = is_string($check['checked_at'] ?? null) ? Carbon::parse($check['checked_at']) : null;

        if ($connection->hasCredentials() && in_array(Crypt::source(), ['missing', 'unreadable', 'invalid'], true)) {
            $findings[] = $this->finding(SetupStatus::BLOCKED, 'secret_missing', false, [], null, SetupRole::DEVELOPER);
        }

        if ($connection->status() !== 'active') {
            [$status, $code] = self::BAD[$connection->status()];
            $findings[] = $this->finding($status, $code, $status === SetupStatus::ATTENTION, [], $edit);
        }

        // A status alone may come from a configuration file: only a check by the service shows that it works.
        if (in_array($connection->status(), ['active', 'degraded'], true)) {
            $days = $this->setting('evidence_days', 30);
            $code = match (true) {
                $at === null, ($check['checked'] ?? true) !== true, !in_array($check['status'] ?? null, ['active', 'degraded'], true),
                // A check that says what it showed confirms only an accepted login; one without is read by its status.
                isset($check['outcome']) && $check['outcome'] !== CheckOutcome::Accepted->value => 'connection_unchecked',
                // Older versions of aFina did not store which settings they checked.
                !isset($check['config_revision'], $check['credentials_revision']) => 'connection_unrevised',
                $check['config_revision'] !== $connection->configRevision(), $check['credentials_revision'] !== $connection->credentialsRevision() => 'connection_changed',
                $at->lessThan(Carbon::now()->subDays($days)) => 'connection_check_old',
                default => null,
            };
            $code === null || $findings[] = $this->unknown($code, ['days' => $days], $edit);
        }

        // Nothing is stopped for it: the connection goes on and is tried again.
        if (($warning = $checks->view($connection)['warning'] ?? null) !== null) {
            $findings[] = $this->finding(SetupStatus::ATTENTION, 'connection_' . $warning['code'], true, [], $edit);
        }

        return SetupResult::of($findings, 'aFina::setup.ok_connection', $at, [], $at === null ? SetupBasis::LOCAL : self::basis($connection));
    }
}
