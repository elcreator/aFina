<?php

namespace Elcreator\aFina\Settings;

use Elcreator\aFina\Delivery\DeliveryStatus;
use Elcreator\aFina\Events\SubscriptionRegistry;
use Elcreator\aFina\Operations\OperationState;
use Illuminate\Support\Facades\DB;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Collects what a change affects. The kernel counts what it stores; what a package does with a setting only the
 * package knows, so without a {@see SettingImpactSource} for it the answer is "unknown".
 */
final class SettingImpacts
{
    /** @var list<SettingImpactSource> */
    private array $sources = [];

    private LoggerInterface $logger;

    public function __construct(private SubscriptionRegistry $subscriptions, ?LoggerInterface $logger = null)
    {
        $this->logger = $logger ?? new NullLogger();
    }

    public function add(SettingImpactSource $source): void
    {
        $this->sources[] = $source;
    }

    /**
     * @param list<array<string, mixed>> $diff
     * @return list<SettingImpact> never empty
     */
    public function of(SettingKey $key, array $diff): array
    {
        $out = [new SettingImpact(SettingImpact::NEW_WORK, SettingImpact::NEW_VERSION, 'aFina::global.setting_impact_new')];
        $pinned = $this->db()->table('afina_setting_uses')->where('target', $key->hash)->count();

        if ($pinned > 0) {
            $out[] = new SettingImpact(SettingImpact::QUEUED, SettingImpact::KEEPS_VERSION, 'aFina::global.setting_impact_pinned', $pinned);
        }

        if ($key->connectionId !== '') {
            array_push($out, ...$this->ofConnection($key->connectionId));
        }

        $told = [];

        foreach ($this->sources as $source) {
            try {
                $impacts = $source->impact($key, $diff);
            } catch (\Throwable $e) {
                $this->logger->warning('aFina: a package could not say what a setting change affects.', ['source' => $source::class, 'kind' => $key->kind, 'error' => $e::class]);
                $impacts = null;
            }

            if ($impacts !== null && $impacts !== []) {
                array_push($told, ...array_values($impacts));
            }
        }

        if ($told === []) {
            return [...$out, new SettingImpact(SettingImpact::OTHER, SettingImpact::UNKNOWN, 'aFina::global.setting_impact_unknown')];
        }

        // A package that answers for a workflow replaces the kernel's "unknown" about it.
        $answered = array_map(static fn (SettingImpact $i) => $i->area . ' ' . $i->workflow, $told);
        $out = array_filter($out, static fn (SettingImpact $i) => $i->effect !== SettingImpact::UNKNOWN || !in_array($i->area . ' ' . $i->workflow, $answered, true));

        return [...array_values($out), ...$told];
    }

    /** @return list<SettingImpact> */
    private function ofConnection(string $id): array
    {
        $out = [];
        $consumers = array_values(array_filter($this->subscriptions->consumers(), fn (string $consumer) => ($this->subscriptions->get($consumer)['connection_id'] ?? '') === $id));

        foreach ($consumers === [] ? [] : $this->db()->table('afina_deliveries')->whereIn('consumer_id', $consumers)
            ->whereIn('status', [DeliveryStatus::QUEUED, DeliveryStatus::RETRY, DeliveryStatus::RUNNING, DeliveryStatus::PARKED])
            ->groupBy('consumer_id')->orderBy('consumer_id')->get(['consumer_id', DB::raw('count(*) as waiting')]) as $row) {
            // Whether a started one recorded its version is up to the consumer.
            $out[] = new SettingImpact(SettingImpact::QUEUED, SettingImpact::UNKNOWN, 'aFina::global.setting_impact_deliveries', (int) $row->waiting, (string) $row->consumer_id);
        }

        $started = $this->db()->table('afina_operations')->where('connection_id', $id)
            ->whereIn('state', [OperationState::PENDING->value, OperationState::RUNNING->value, OperationState::UNKNOWN->value])->count();

        if ($started > 0) {
            $out[] = new SettingImpact(SettingImpact::QUEUED, SettingImpact::UNKNOWN, 'aFina::global.setting_impact_operations', $started);
        }

        $documents = $this->db()->table('afina_documents')->where('connection_id', $id)->count();
        $out[] = new SettingImpact(SettingImpact::ISSUED, SettingImpact::KEEPS_VERSION, 'aFina::global.setting_impact_documents', $documents);

        return $out;
    }

    private function db(): \Illuminate\Database\Connection
    {
        return DB::connection();
    }
}
