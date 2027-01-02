<?php

namespace Elcreator\aFina\Connections;

use Elcreator\aFina\Connectors\ConnectorManifest;
use Elcreator\aFina\Connectors\ConnectorRegistry;
use Elcreator\aFina\Guidance\SettingHelp;
use Elcreator\aFina\Security\SecretMask;
use Illuminate\Container\Container;

/**
 * Connection kinds of the registered connectors: their public and secret settings, and their
 * read-only `health()` as the check. A health answer with `status` (active, degraded,
 * needs_reauth, error) sets that status; otherwise `ok` decides, and a missing `ok` counts as fine.
 */
final class ConnectorConnectionSource implements ValidatingConnectionSource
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
                $type === 'enum' ? $options : [], (string) ($field['label'] ?? ''), (string) ($field['help'] ?? ''),
                pattern: (string) ($field['pattern'] ?? ''), afterCreate: (bool) ($field['after_create'] ?? false), default: $field['default'] ?? null,
                guide: SettingHelp::from($field['guide'] ?? null));
        }

        foreach ($manifest->secretSettings as $field) {
            $fields[] = new ConnectionField($field['key'], $field['type'] === 'text' ? 'text' : 'string', (bool) ($field['required'] ?? false), true,
                [], (string) ($field['label'] ?? ''), (string) ($field['help'] ?? ''),
                pattern: (string) ($field['pattern'] ?? ''), afterCreate: (bool) ($field['after_create'] ?? false), guide: SettingHelp::from($field['guide'] ?? null));
        }

        return new ConnectionSchema($manifest->id, $manifest->type, array_values($manifest->environments), $fields, $manifest->labelKey,
            accountPattern: $manifest->accountPattern, accountHelp: $manifest->accountHelp);
    }

    public function validate(array $fields, ConnectionSchema $schema, string $environment, ?Connection $current = null): array
    {
        $validate = [$this->registry->get($schema->provider)->connectorClass, 'validateSettings'];

        return is_callable($validate) ? $validate($fields, $environment) : [];
    }

    public function check(Connection $connection, ?string $actorId): ?ConnectionCheck
    {
        $connector = Container::getInstance()->make($this->registry->get($connection->provider())->connectorClass);
        $health = $connector->health($connection);

        $status = $health['status'] ?? null;
        $status = is_string($status) && in_array($status, self::HEALTH_STATUSES, true)
            ? $status
            : ((bool) ($health['ok'] ?? true) ? 'active' : 'error');

        $outcome = $health['outcome'] ?? null;

        return new ConnectionCheck($status, self::message($health), self::checks($health),
            outcome: $outcome instanceof CheckOutcome ? $outcome : (is_string($outcome) ? CheckOutcome::tryFrom($outcome) : null));
    }

    public function deleteBlockers(Connection $connection): array
    {
        return [];
    }

    /** The connector's message, else what its failed or warning steps say (their `message_key`, or the code). */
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
                $failed[] = self::translated($step) ?? (string) ($step['id'] ?? '?') . ': ' . (string) ($step['code'] ?? $step['status']);
            }
        }

        return SecretMask::redact(implode(' ', $failed), 500);
    }

    /** @param array<string, mixed> $step */
    private static function translated(array $step): ?string
    {
        $key = $step['message_key'] ?? null;
        $app = Container::getInstance();

        if (!is_string($key) || $key === '' || !$app->bound('translator')) {
            return null;
        }

        $text = $app->make('translator')->get($key, array_filter(is_array($step['replace'] ?? null) ? $step['replace'] : [], 'is_scalar'));

        return is_string($text) && $text !== $key ? $text . (is_string($step['code'] ?? null) ? " ({$step['code']})" : '') : null;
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
