<?php

namespace Elcreator\aFina\Connections;

use Elcreator\aFina\Connectors\ConnectorManifest;
use Elcreator\aFina\Connectors\ConnectorRegistry;
use Elcreator\aFina\Security\SecretMask;
use Illuminate\Container\Container;

/**
 * Connection kinds of the registered connectors: their public and secret settings, and their
 * read-only `health()` as the check. A health answer with `status` (active, degraded,
 * needs_reauth, error) sets that status; otherwise `ok` decides, and a missing `ok` counts as fine.
 */
final class ConnectorConnectionSource implements ConnectionSource
{
    private const HEALTH_STATUSES = ['active', 'degraded', 'needs_reauth', 'error'];

    public function __construct(private ConnectorRegistry $registry)
    {
    }

    public function schemas(): array
    {
        return array_map(static fn (ConnectorManifest $m) => self::schemaOf($m), $this->registry->all());
    }

    public static function schemaOf(ConnectorManifest $manifest): ConnectionSchema
    {
        $fields = [];

        foreach ($manifest->publicSettings as $field) {
            $options = array_values(array_map('strval', (array) ($field['options'] ?? [])));
            $type = match ($field['type']) {
                'select' => $options === [] ? 'string' : 'enum',
                default => $field['type'],
            };
            $fields[] = new ConnectionField($field['key'], $type, (bool) ($field['required'] ?? false), false,
                $type === 'enum' ? $options : [], (string) ($field['label'] ?? ''), (string) ($field['help'] ?? ''));
        }

        foreach ($manifest->secretSettings as $field) {
            $fields[] = new ConnectionField($field['key'], $field['type'] === 'text' ? 'text' : 'string', (bool) ($field['required'] ?? false), true,
                [], (string) ($field['label'] ?? ''), (string) ($field['help'] ?? ''));
        }

        return new ConnectionSchema($manifest->id, $manifest->type, array_values($manifest->environments), $fields, $manifest->labelKey);
    }

    public function check(Connection $connection, ?string $actorId): ?ConnectionCheck
    {
        $connector = Container::getInstance()->make($this->registry->get($connection->provider())->connectorClass);
        $health = $connector->health($connection);

        $status = $health['status'] ?? null;
        $status = is_string($status) && in_array($status, self::HEALTH_STATUSES, true)
            ? $status
            : ((bool) ($health['ok'] ?? true) ? 'active' : 'error');

        return new ConnectionCheck($status, self::message($health), self::checks($health));
    }

    public function deleteBlockers(Connection $connection): array
    {
        return [];
    }

    /** The connector's message, else the codes of its failed or warning steps. */
    private static function message(array $health): string
    {
        foreach (['message', 'error'] as $key) {
            if (is_string($health[$key] ?? null) && trim($health[$key]) !== '') {
                return SecretMask::redact($health[$key], 500);
            }
        }

        $failed = [];

        foreach (is_array($health['steps'] ?? null) ? $health['steps'] : [] as $step) {
            if (is_array($step) && in_array($step['status'] ?? null, ['fail', 'warn'], true)) {
                $failed[] = (string) ($step['id'] ?? '?') . ': ' . (string) ($step['code'] ?? $step['status']);
            }
        }

        return SecretMask::redact(implode('; ', $failed), 500);
    }

    /** @return array<string, scalar|null> */
    private static function checks(array $health): array
    {
        $out = [];

        foreach (is_array($health['steps'] ?? null) ? $health['steps'] : [] as $step) {
            if (is_array($step) && is_string($step['id'] ?? null)) {
                $out[$step['id']] = is_scalar($step['status'] ?? null) ? $step['status'] : null;
            }
        }

        foreach (is_array($health['checks'] ?? null) ? $health['checks'] : [] as $key => $value) {
            if (is_string($key) && (is_scalar($value) || $value === null)) {
                $out[$key] = $value;
            }
        }

        return $out;
    }
}
