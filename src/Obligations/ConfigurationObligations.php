<?php

namespace Elcreator\aFina\Obligations;

use Elcreator\aFina\Capabilities\CapabilityAnswer;
use Elcreator\aFina\Capabilities\CapabilityLevel;
use Elcreator\aFina\Capabilities\CapabilityQuery;
use Elcreator\aFina\Capabilities\CapabilityReason;
use Elcreator\aFina\Capabilities\CapabilityRegistry;
use Elcreator\aFina\Connections\ConnectionInterface;
use Elcreator\aFina\Review\ReviewLink;

/**
 * Accounting work a connection's package says it does but this connection cannot do as it is set up now: an export
 * switched off, a missing permission, a connection that is not active. Read from the capability declarations and the
 * live settings; nothing is called. Such a duty is `blocked` until the setting is changed, and `unknown` where the
 * setting could not be read. The package's own manual route is the remedy a person can follow meanwhile.
 */
final class ConfigurationObligations implements ObligationSource
{
    public const KEY = 'configuration';

    private const REASONS = [CapabilityReason::SETTING_OFF, CapabilityReason::PERMISSION_MISSING, CapabilityReason::CONNECTION_INACTIVE, CapabilityReason::LIVE_STATE_UNKNOWN];

    /** @param \Closure(): iterable<ConnectionInterface> $connections the connections to look at, such as `fn () => $repository->list()` */
    public function __construct(private CapabilityRegistry $capabilities, private \Closure $connections)
    {
    }

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return 'aFina::global.obligation_source_configuration';
    }

    public function filters(): array
    {
        return ['connection', 'environment'];
    }

    public function counts(ObligationScope $scope): array
    {
        $counts = [];

        foreach ($this->all($scope) as $o) {
            $counts[$o->state] = ($counts[$o->state] ?? 0) + 1;
        }

        return $counts;
    }

    public function page(ObligationScope $scope, int $page): ObligationPage
    {
        $want = $scope->states();
        $all = array_values(array_filter($this->all($scope), static fn (Obligation $o) => in_array($o->state, $want, true)));
        $size = self::PAGE_SIZE;

        return new ObligationPage(array_slice($all, (max(1, $page) - 1) * $size, $size), count($all) > max(1, $page) * $size);
    }

    public function find(string $ref, ObligationScope $scope): ?Obligation
    {
        foreach ($this->all(new ObligationScope(now: $scope->now)) as $o) {
            if ($o->ref === $ref) {
                return $o;
            }
        }

        return null;
    }

    /** @return list<Obligation> */
    private function all(ObligationScope $scope): array
    {
        $out = [];

        foreach (($this->connections)() as $connection) {
            if (($scope->filter('connection') ?? $connection->id()) !== $connection->id() || ($scope->filter('environment') ?? $connection->environment()) !== $connection->environment()) {
                continue;
            }

            $inactive = false;

            foreach ($this->answers($connection) as $answer) {
                if (!$this->lowered($answer)) {
                    continue;
                }

                // an inactive connection lowers every line: one duty for it, not one per line
                if ($answer->reason === CapabilityReason::CONNECTION_INACTIVE) {
                    if ($inactive) {
                        continue;
                    }

                    $inactive = true;
                }

                $out[] = $this->obligation($connection->id(), $connection->provider(), $connection->environment(), $answer);
            }
        }

        return $out;
    }

    /**
     * One answer per declared line, asked in the line's own jurisdiction: a line declared for one country is not asked
     * without it, which would answer that nobody tested it. A line for one kind of legal entity is left to the
     * setup (the entity is not known here).
     *
     * @return list<CapabilityAnswer>
     */
    private function answers(ConnectionInterface $connection): array
    {
        $out = [];

        foreach ($this->capabilities->declaration($connection->provider())?->capabilities ?? [] as $line) {
            $key = "{$line->area->value}/{$line->transaction->value}/{$line->jurisdiction}";

            if ($line->entity === '' && !isset($out[$key])) {
                $out[$key] = $this->capabilities->forConnection($connection, new CapabilityQuery($line->area, $line->transaction, $line->jurisdiction));
            }
        }

        return array_values($out);
    }

    private function lowered(CapabilityAnswer $a): bool
    {
        $declared = $a->capability?->level;

        return $a->reason !== null && in_array($a->reason, self::REASONS, true) && in_array($declared, [CapabilityLevel::AUTOMATED, CapabilityLevel::ASSISTED], true);
    }

    private function obligation(string $connection, string $provider, string $environment, CapabilityAnswer $a): Obligation
    {
        $inactive = $a->reason === CapabilityReason::CONNECTION_INACTIVE;
        $needs = array_map(static fn ($n) => $n->key, [...$a->unmet, ...$a->unknown]);
        $part = $inactive ? 'connection' : $a->query->area->value . '/' . $a->query->transaction->value . ($a->query->jurisdiction === '' ? '' : '/' . $a->query->jurisdiction);

        return new Obligation(
            source: self::KEY,
            ref: "{$connection}:{$part}:{$a->reason->value}",
            kind: $a->reason->value,
            title: $inactive ? 'aFina::global.obligation_configuration_inactive' : 'aFina::global.obligation_configuration',
            state: $a->reason === CapabilityReason::LIVE_STATE_UNKNOWN ? ObligationState::UNKNOWN : ObligationState::BLOCKED,
            origin: 'aFina::global.obligation_origin_capability',
            titleParams: ['provider' => $provider, 'area' => $a->query->area->value, 'transaction' => $a->query->transaction->value . ($a->query->jurisdiction === '' ? '' : ' ' . $a->query->jurisdiction)],
            connectionId: $connection,
            provider: $provider,
            environment: $environment,
            flags: $a->reason === CapabilityReason::SETTING_OFF ? [Obligation::FLAG_DISABLED_EXPORT, Obligation::FLAG_MISSING_CONFIGURATION]
                : ($a->reason === CapabilityReason::PERMISSION_MISSING ? [Obligation::FLAG_MISSING_CONFIGURATION] : []),
            links: [new ReviewLink('aFina::global.obligation_link_connections', '?tab=connections&edit=' . rawurlencode($connection))],
            remedy: $a->unmet[0]->remedy ?? ($a->manualRoute !== '' ? $a->manualRoute : 'aFina::global.obligation_remedy_configuration'),
            details: ['needs' => implode(', ', $needs), 'permissions_checked_at' => $a->permissionsCheckedAt === null ? null : \Elcreator\aFina\Events\Timestamp::format($a->permissionsCheckedAt)],
        );
    }
}
