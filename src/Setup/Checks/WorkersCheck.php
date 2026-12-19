<?php

namespace Elcreator\aFina\Setup\Checks;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Delivery\DeliveryWorker;
use Elcreator\aFina\Delivery\Heartbeat;
use Elcreator\aFina\Jobs\JobWorker;
use Elcreator\aFina\Setup\SetupResult;
use Elcreator\aFina\Setup\SetupRole;
use Elcreator\aFina\Setup\SetupScope;
use Elcreator\aFina\Setup\SetupStatus;
use Elcreator\aFina\Setup\SetupTarget;

/** Whether the background runs that carry everything to the services are running. */
final class WorkersCheck extends KernelCheck
{
    public function key(): string
    {
        return 'workers';
    }

    public function scopes(): array
    {
        return [SetupScope::site()];
    }

    public function run(SetupScope $scope): SetupResult
    {
        if (array_filter($this->app->make(ConnectionRepository::class)->list(), static fn (Connection $c) => $c->status() !== 'disabled') === []) {
            return SetupResult::inapplicable('aFina::setup.none_connections');
        }

        $heartbeat = $this->app->make(Heartbeat::class);
        $findings = [];

        foreach ([DeliveryWorker::WORKER => 'worker_deliver', JobWorker::WORKER => 'worker_jobs'] as $worker => $code) {
            if (!$heartbeat->isFresh($worker, Heartbeat::STALE_SECONDS)) {
                $findings[] = $this->finding(SetupStatus::BLOCKED, $code, false, [], SetupTarget::tab('overview'), SetupRole::DEVELOPER);
            }
        }

        return SetupResult::of($findings, 'aFina::setup.ok_workers');
    }
}
