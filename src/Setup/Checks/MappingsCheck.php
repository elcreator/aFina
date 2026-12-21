<?php

namespace Elcreator\aFina\Setup\Checks;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Delivery\MissingMappings;
use Elcreator\aFina\Guidance\GuidanceException;
use Elcreator\aFina\Guidance\SettingId;
use Elcreator\aFina\Mappings\MappingQuery;
use Elcreator\aFina\Mappings\MappingRepository;
use Elcreator\aFina\Setup\MappingNeed;
use Elcreator\aFina\Setup\SetupResult;
use Elcreator\aFina\Setup\SetupRole;
use Elcreator\aFina\Setup\SetupStatus;
use Elcreator\aFina\Setup\SetupTarget;
use Elcreator\aFina\Support\Label;

/** Whether the mappings a connection needs are there: those its package names and those deliveries stopped on. */
final class MappingsCheck extends ConnectionKernelCheck
{
    public function key(): string
    {
        return 'mappings';
    }

    protected function inspect(Connection $connection): SetupResult
    {
        $mappings = $this->app->make(MappingRepository::class);
        [$setup, $silent] = $this->described($connection, 'mappings', 'mappings_undeclared');
        $findings = [];
        $reported = [];

        foreach ($setup->mappings ?? [] as $need) {
            $missing = $this->missing($mappings, $connection, $need);

            if ($missing === null) {
                continue;
            }

            $reported = [...$reported, ...array_map(static fn (string $key) => $need->domain . ':' . $key, $missing)];
            $findings[] = $this->finding($need->blocks ? SetupStatus::BLOCKED : SetupStatus::ATTENTION, $missing === [] ? 'mapping_none' : 'mapping_missing', !$need->blocks,
                ['domain' => Label::resolve($this->app, $need->label, $need->domain), 'keys' => self::few($missing)], self::target($connection, $need->domain), $need->who);
        }

        $waiting = [];

        foreach ($this->app->make(MissingMappings::class)->of($connection) as [, $domain, $key]) {
            if (!in_array($domain . ':' . $key, $reported, true) && $mappings->resolve(new MappingQuery($domain, $key, $connection->id(), $connection->environment(), allowDefault: true)) === null) {
                $waiting[$domain][] = $key;
            }
        }

        foreach ($waiting as $domain => $keys) {
            $findings[] = $this->finding(SetupStatus::BLOCKED, 'mapping_waiting', false, ['domain' => $domain, 'keys' => self::few($keys)], self::target($connection, $domain), SetupRole::ACCOUNTANT);
        }

        $silent === null || $findings[] = $silent;

        return $setup?->mappings === [] && $findings === [] ? SetupResult::inapplicable('aFina::setup.none_mappings') : SetupResult::of($findings, 'aFina::setup.ok_mappings');
    }

    /** @return ?list<string> the keys without a mapping, [] when the domain has none at all, null when nothing is missing */
    private function missing(MappingRepository $mappings, Connection $connection, MappingNeed $need): ?array
    {
        if ($need->keys !== []) {
            $missing = array_values(array_filter(array_map('strval', $need->keys), static fn (string $key) => $mappings->resolve(
                new MappingQuery($need->domain, $key, $connection->id(), $connection->environment(), $need->source, $need->allowDefault)) === null));

            return $missing === [] ? null : $missing;
        }

        foreach ([[$connection->id(), $need->source], ...($need->allowDefault ? [['', '']] : [])] as [$id, $source]) {
            $cursor = null;

            do {
                $page = $mappings->page($id, $connection->environment(), MappingRepository::MAX_PAGE, [$need->domain], $cursor);

                foreach ($page->items as $mapping) {
                    if ($mapping->source === $source) {
                        return null;
                    }
                }
            } while (($cursor = $page->nextCursor) !== null);
        }

        return [];
    }

    private static function target(Connection $connection, string $domain): SetupTarget
    {
        try {
            return SetupTarget::setting(SettingId::mapping($connection->provider(), $domain), $connection->id());
        } catch (GuidanceException) {
            return SetupTarget::tab('mappings', ['connection' => $connection->id()]);
        }
    }
}
