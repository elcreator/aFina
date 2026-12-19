<?php

namespace Elcreator\aFina\Setup\Checks;

use Elcreator\aFina\Capabilities\Capability;
use Elcreator\aFina\Capabilities\CapabilityAnswer;
use Elcreator\aFina\Capabilities\CapabilityNeed;
use Elcreator\aFina\Capabilities\CapabilityQuery;
use Elcreator\aFina\Capabilities\CapabilityRegistry;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionSources;
use Elcreator\aFina\Guidance\GuidanceException;
use Elcreator\aFina\Guidance\SettingId;
use Elcreator\aFina\Setup\SetupFinding;
use Elcreator\aFina\Setup\SetupRole;
use Elcreator\aFina\Setup\SetupTarget;

/** Checks over the accounting capabilities a package declares ({@see CapabilityRegistry}). */
abstract class CapabilityKernelCheck extends ConnectionKernelCheck
{
    /**
     * An answer for each declared line that holds for this connection today, whatever its country: what a line needs
     * has to be switched on before the country matters.
     *
     * @param \Closure(Capability): bool $only
     * @param bool $unmatched set when a line is for an edition or a kind of company and none is for this connection's
     * @return list<CapabilityAnswer>
     */
    protected function answers(Connection $connection, \Closure $only, ?bool &$unmatched = null): array
    {
        $registry = $this->app->make(CapabilityRegistry::class);
        $out = [];
        $unmatched = false;

        foreach ($registry->declaration($connection->provider())?->capabilities ?? [] as $line) {
            $query = new CapabilityQuery($line->area, $line->transaction, $line->jurisdiction);

            if (!$line->holdsOn($query->day) || !$only($line)) {
                continue;
            }

            $answer = $registry->forConnection($connection, $query);

            if ($answer->capability === $line) {
                $out[] = $answer;
            } elseif ($answer->capability === null) {
                $unmatched = true;
            }
        }

        return $out;
    }

    protected function unmatched(Connection $connection): SetupFinding
    {
        return $this->unknown('capabilities_unmatched', ['provider' => $connection->provider()], self::edit($connection), SetupRole::DEVELOPER);
    }

    /** Whether a line depends on a setting or a permission (CapabilityNeed::SETTING, PERMISSION). */
    protected static function depends(Capability $line, string $kind): bool
    {
        return in_array($kind, array_column($line->needs, 'kind'), true);
    }

    /** Why nothing can be said about the package's capabilities; null when it declares them. */
    protected function undeclared(Connection $connection): ?SetupFinding
    {
        $registry = $this->app->make(CapabilityRegistry::class);

        return $registry->declaration($connection->provider()) !== null ? null
            : $this->unknown($registry->error($connection->provider()) === null ? 'capabilities_undeclared' : 'capabilities_refused', ['provider' => $connection->provider()], null, SetupRole::DEVELOPER);
    }

    /**
     * @param list<CapabilityAnswer> $answers
     * @param string $list unmet or unknown
     * @return array<array-key, CapabilityNeed> by key, each once
     */
    protected static function needs(array $answers, string $list, string $kind): array
    {
        $out = [];

        foreach ($answers as $answer) {
            foreach ($answer->{$list} as $need) {
                if ($need->kind === $kind) {
                    $out[$need->key] ??= $need;
                }
            }
        }

        return $out;
    }

    /** The setting itself where the need has the key of one, else the connection. */
    protected function settingTarget(Connection $connection, CapabilityNeed $need): SetupTarget
    {
        $field = $this->app->bound(ConnectionSources::class) ? $this->app->make(ConnectionSources::class)->schema($connection->provider())?->field($need->key) : null;

        try {
            return $field === null ? self::edit($connection) : SetupTarget::setting(SettingId::connection($connection->provider(), $field->key), $connection->id());
        } catch (GuidanceException) {
            return self::edit($connection);
        }
    }
}
