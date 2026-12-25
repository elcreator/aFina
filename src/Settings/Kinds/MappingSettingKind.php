<?php

namespace Elcreator\aFina\Settings\Kinds;

use Elcreator\aFina\Connections\ConnectionException;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Connectors\ConnectorRegistry;
use Elcreator\aFina\Connectors\DecisionDomains;
use Elcreator\aFina\Connectors\MappingValueValidator;
use Elcreator\aFina\Mappings\MappingChange;
use Elcreator\aFina\Mappings\MappingException;
use Elcreator\aFina\Mappings\MappingQuery;
use Elcreator\aFina\Mappings\MappingRepository;
use Elcreator\aFina\Mappings\MappingValue;
use Elcreator\aFina\Security\Actor;
use Elcreator\aFina\Settings\SettingDecision;
use Elcreator\aFina\Settings\SettingException;
use Elcreator\aFina\Settings\SettingKey;
use Elcreator\aFina\Settings\SettingKind;
use Elcreator\aFina\Settings\SettingState;
use Illuminate\Contracts\Container\Container;

/** One mapping, such as the tax code of a rate. Its value is the mapped one; null removes the mapping. */
final class MappingSettingKind implements SettingKind
{
    public const KIND = 'mapping';

    private const MAX_BYTES = 4096;

    public function __construct(private Container $app, private MappingRepository $mappings)
    {
    }

    public static function key(string $domain, string $sourceKey, string $connectionId = '', string $environment = '', string $source = ''): SettingKey
    {
        $parts = [$connectionId, $source, $domain, $sourceKey];
        // A key that is not UTF-8 is a mapping too.
        $id = json_encode($parts, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: json_encode(['base64', ...array_map(base64_encode(...), $parts)], JSON_THROW_ON_ERROR);

        return new SettingKey(self::KIND, $id, $environment, $connectionId);
    }

    /** The order source a mapping key names; null when the key does not name a mapping. */
    public static function sourceOf(SettingKey $key): ?string
    {
        try {
            return self::query($key)->source;
        } catch (SettingException) {
            return null;
        }
    }

    /** The state of a mapping row for the settings history; null for one that was never saved. */
    public static function state(?MappingValue $mapping): SettingState
    {
        return $mapping === null ? new SettingState(null) : new SettingState(
            $mapping->tombstone ? null : $mapping->value,
            $mapping->revision,
            match ($mapping->managedBy) {
                'config' => SettingState::FILE,
                'hosted' => SettingState::HOSTED,
                default => SettingState::MANAGER,
            },
            $mapping->domain . ':' . $mapping->sourceKey,
        );
    }

    public function kind(): string
    {
        return self::KIND;
    }

    public function read(SettingKey $key, bool $lock = false): SettingState
    {
        $query = self::query($key);
        $found = $this->mappings->getExact($query, $lock);

        return $found === null ? new SettingState(null, label: $query->domain . ':' . $query->sourceKey) : self::state($found);
    }

    public function validate(SettingKey $key, mixed $value, SettingState $current, bool $remote): mixed
    {
        $query = self::query($key);

        if ($value === null) {
            return null;
        }

        if ($value === '' || $value === []) {
            throw new SettingException(SettingException::INVALID, "The mapping {$query->domain}:{$query->sourceKey} needs a value.", $key);
        }

        if ($remote && $query->connectionId !== '') {
            $value = $this->checked($key, $query, $value);
        }

        if (strlen((string) json_encode($value)) > self::MAX_BYTES) {
            throw new SettingException(SettingException::INVALID, 'A mapping value is at most 4 KiB of JSON.', $key);
        }

        return $value;
    }

    public function write(SettingKey $key, mixed $value, SettingState $current, SettingDecision $decision): void
    {
        $query = self::query($key);
        $this->assertMayDecide($key, (string) $decision->actor);
        $stored = $this->mappings->getExact($query, true);

        try {
            $this->mappings->put(new MappingChange($query->domain, $query->sourceKey, $value, $query->connectionId, $query->environment, $query->source,
                $stored === null ? null : $current->version, tombstone: $value === null, metadata: array_filter(['saved_by' => $decision->actor, 'reason' => $decision->reason]) + ($stored->metadata ?? []),
                decision: $decision));
        } catch (MappingException $e) {
            throw new SettingException($e->reason === MappingException::MANAGED ? SettingException::MANAGED : SettingException::STALE, 'The mapping was changed meanwhile.', $key, $e);
        }
    }

    /** @throws SettingException PEOPLE_ONLY when the mapping is an accounting decision and the actor an agent */
    public function assertMayDecide(SettingKey $key, string $actor): void
    {
        $query = self::query($key);

        if (Actor::isAgent($actor) && (new DecisionDomains($this->app))->has($query->connectionId, $query->domain)) {
            throw new SettingException(SettingException::PEOPLE_ONLY, DecisionDomains::refusal($query->domain), $key);
        }
    }

    public function applied(SettingKey $key, SettingDecision $decision): void
    {
    }

    /** Mappings can be thousands; they are compared when they are used or changed. */
    public function watched(): iterable
    {
        return [];
    }

    /** The mapping a key names. */
    public static function query(SettingKey $key): MappingQuery
    {
        $parts = json_decode($key->id, true);

        if (is_array($parts) && count($parts) === 5 && $parts[0] === 'base64' && array_filter($parts, 'is_string') === $parts) {
            $parts = array_map(static fn (string $part) => (string) base64_decode($part, true), array_slice($parts, 1));
        }

        if (!is_array($parts) || count($parts) !== 4 || array_filter($parts, 'is_string') !== $parts || $parts[0] !== $key->connectionId || $parts[2] === '' || $parts[3] === '') {
            throw new SettingException(SettingException::INVALID, 'The key does not name a mapping.', $key);
        }

        return new MappingQuery($parts[2], $parts[3], $parts[0], $key->environment, $parts[1]);
    }

    /** The connector's own check; without one any value is accepted, as in the mapping form. */
    private function checked(SettingKey $key, MappingQuery $query, mixed $value): mixed
    {
        try {
            $connection = $this->app->make(ConnectionRepository::class)->get($query->connectionId);
        } catch (ConnectionException) {
            throw new SettingException(SettingException::INVALID, 'The connection of the mapping does not exist.', $key);
        }

        if ($connection->environment() !== $query->environment) {
            throw new SettingException(SettingException::INVALID, 'The connection of the mapping belongs to another environment.', $key);
        }

        $registry = $this->app->make(ConnectorRegistry::class);
        $class = $registry->has($connection->provider()) ? $registry->get($connection->provider())->connectorClass : null;

        if ($class === null || !is_subclass_of($class, MappingValueValidator::class)) {
            return $value;
        }

        try {
            $check = $this->app->make($class)->validateMapping($connection, $query->domain, $query->sourceKey, $value);
        } catch (\Throwable $e) {
            // The connector's text may carry details of the service.
            throw new SettingException(SettingException::INVALID, "The connected service could not check the mapping {$query->domain}:{$query->sourceKey}.", $key, $e);
        }

        if (!$check->ok) {
            throw new SettingException(SettingException::INVALID, $check->message, $key);
        }

        return $check->normalized ? $check->value : $value;
    }
}
