<?php

namespace Elcreator\aFina\Settings\Kinds;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionChange;
use Elcreator\aFina\Connections\ConnectionException;
use Elcreator\aFina\Connections\ConnectionManager;
use Elcreator\aFina\Connections\ConnectionRefused;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Connections\RevisionConflictException;
use Elcreator\aFina\Settings\SettingDecision;
use Elcreator\aFina\Settings\SettingException;
use Elcreator\aFina\Settings\SettingKey;
use Elcreator\aFina\Settings\SettingKind;
use Elcreator\aFina\Settings\SettingState;
use Illuminate\Contracts\Container\Container;

/**
 * The public settings of a connection, as one value: all settings of the form. Credentials, the status and the sync
 * mode are not part of it. Connections are added and removed elsewhere; here they only change.
 */
final class ConnectionSettingKind implements SettingKind
{
    public const KIND = 'connection';

    /** The container, as connections need the encryption key: without one, other settings still work. */
    public function __construct(private Container $app)
    {
    }

    public static function key(Connection $connection): SettingKey
    {
        return new SettingKey(self::KIND, $connection->id(), $connection->environment(), $connection->id());
    }

    public function kind(): string
    {
        return self::KIND;
    }

    public function read(SettingKey $key, bool $lock = false): SettingState
    {
        // Another key for the same connection would have a history and plans of its own.
        if ($key->connectionId !== $key->id) {
            throw new SettingException(SettingException::INVALID, 'The key does not name a connection.', $key);
        }

        try {
            $connection = $lock ? $this->connections()->withLock($key->id, static fn (Connection $c) => $c) : $this->connections()->get($key->id);
        } catch (ConnectionException) {
            return new SettingState(null);
        }

        if ($connection->environment() !== $key->environment) {
            throw new SettingException(SettingException::NOT_FOUND, 'The connection belongs to another environment.', $key);
        }

        return $this->connections()->settingState($connection);
    }

    public function validate(SettingKey $key, mixed $value, SettingState $current, bool $remote): mixed
    {
        if ($current->value === null || !is_array($value)) {
            throw new SettingException(SettingException::INVALID, $current->value === null ? 'The connection does not exist.' : 'The settings of a connection are a map; disable or delete the connection itself to remove it.', $key);
        }

        try {
            return $this->manager()->checkedSettings($key->id, $value, $remote);
        } catch (ConnectionRefused $e) {
            throw new SettingException($e->reason === ConnectionRefused::MANAGED_IN_CONFIG ? SettingException::MANAGED : SettingException::INVALID, $e->getMessage(), $key, $e);
        }
    }

    public function write(SettingKey $key, mixed $value, SettingState $current, SettingDecision $decision): void
    {
        $connection = $this->connections()->get($key->id);

        try {
            $this->connections()->upsert(new ConnectionChange($connection->provider(), $connection->type(), $connection->environment(), $connection->accountKey(), $connection->status(),
                $value, $current->version, decision: $decision));
        } catch (RevisionConflictException $e) {
            throw new SettingException(SettingException::STALE, 'The connection was changed meanwhile.', $key, $e);
        }
    }

    /** Asks the service whether it accepts the connection as it is now; parked deliveries are not woken. */
    public function applied(SettingKey $key, SettingDecision $decision): void
    {
        $this->manager()->test($key->id, $decision->actor);
    }

    public function watched(): iterable
    {
        foreach ($this->connections()->list() as $connection) {
            yield self::key($connection);
        }
    }

    private function connections(): ConnectionRepository
    {
        return $this->app->make(ConnectionRepository::class);
    }

    private function manager(): ConnectionManager
    {
        return $this->app->make(ConnectionManager::class);
    }
}
