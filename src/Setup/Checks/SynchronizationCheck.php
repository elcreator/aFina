<?php

namespace Elcreator\aFina\Setup\Checks;

use Carbon\Carbon;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Delivery\ConsumerPauses;
use Elcreator\aFina\Delivery\DeliveryLane;
use Elcreator\aFina\Delivery\DeliveryStatus;
use Elcreator\aFina\Delivery\MissingMappings;
use Elcreator\aFina\Setup\SetupResult;
use Elcreator\aFina\Setup\SetupStatus;
use Elcreator\aFina\Setup\SetupTarget;
use Elcreator\aFina\Support\Label;
use Illuminate\Support\Facades\DB;

/** Whether a connection keeps up: its deliveries are neither paused nor late, and its package's regular runs succeed. */
final class SynchronizationCheck extends ConnectionKernelCheck
{
    public function key(): string
    {
        return 'synchronization';
    }

    protected function inspect(Connection $connection): SetupResult
    {
        $consumers = $this->app->make(MissingMappings::class)->consumersOf($connection);
        $findings = [];

        foreach ($this->app->make(ConsumerPauses::class)->all() as $pause) {
            if ($pause['paused'] && in_array($pause['consumer_id'], $consumers, true)) {
                $findings[] = $this->finding(SetupStatus::BLOCKED, 'sync_paused', false, ['consumer' => $pause['consumer_id']], SetupTarget::tab('consumers'));
            }
        }

        $minutes = $this->setting('late_minutes', 60);

        if ($consumers !== [] && $this->late($consumers, $minutes)) {
            $findings[] = $this->finding(SetupStatus::ATTENTION, 'sync_late', true, ['minutes' => $minutes],
                SetupTarget::tab('deliveries', count($consumers) === 1 ? ['consumer' => $consumers[0]] : []));
        }

        [$setup, $silent] = $this->described($connection, 'syncs', 'sync_undeclared');
        $silent === null || $findings[] = $silent;
        $evidence = null;

        foreach ($setup->syncs ?? [] as $sync) {
            $label = Label::resolve($this->app, $sync->label, $connection->provider());

            if ($sync->lastSuccessAt === null) {
                $findings[] = $this->unknown('sync_never', ['sync' => $label], self::edit($connection));
            } elseif ($sync->lastSuccessAt < Carbon::now()->subMinutes($sync->maxAgeMinutes)) {
                $findings[] = $this->finding(SetupStatus::ATTENTION, 'sync_old', true, ['sync' => $label], self::edit($connection));
            }

            // The oldest one: the answer is no fresher than that.
            $evidence = $sync->lastSuccessAt !== null && ($evidence === null || $sync->lastSuccessAt < $evidence) ? $sync->lastSuccessAt : $evidence;
        }

        return $consumers === [] && $setup?->syncs === [] ? SetupResult::inapplicable('aFina::setup.none_sync') : SetupResult::of($findings, 'aFina::setup.ok_sync', $evidence);
    }

    /**
     * Whether a delivery is due for longer than that and nobody tried it. One that fails is tried again and stays
     * young: it is a case of its own, not a gap of the setup.
     *
     * @param list<string> $consumers
     */
    private function late(array $consumers, int $minutes): bool
    {
        $before = Carbon::now()->subMinutes($minutes);

        return DB::connection()->table('afina_deliveries')->whereIn('consumer_id', $consumers)->where('lane', DeliveryLane::LIVE)
            ->whereIn('status', [DeliveryStatus::QUEUED, DeliveryStatus::RETRY])
            ->where(static fn ($q) => $q->where('next_at', '<', $before)->orWhere(static fn ($n) => $n->whereNull('next_at')->where('created_at', '<', $before)))
            ->exists();
    }
}
