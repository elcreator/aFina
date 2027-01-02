<?php

namespace Elcreator\aFina\Finance\Payments;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionCheck;
use Elcreator\aFina\Connections\ConnectionField;
use Elcreator\aFina\Connections\ConnectionSchema;
use Elcreator\aFina\Connections\ValidatingConnectionSource;
use Elcreator\aFina\Connections\WebhookConnectionSource;
use Elcreator\aFina\Finance\Data\ProviderManifest;
use Elcreator\aFina\Finance\ProviderRegistry;
use Elcreator\aFina\Finance\Webhooks\WebhookReceiver;
use Elcreator\aFina\Guidance\SettingHelp;
use Elcreator\aFina\Webhooks\WebhookEndpoint;
use Illuminate\Support\Facades\Schema;

/**
 * Payment providers as connection kinds: the manifest's config schema (secret fields go to the
 * credentials), `test` next to `live` when the provider has a sandbox, {@see ConnectionTester}
 * as the check, and payments that still refer to a connection keep it from being deleted.
 */
final class FinanceConnectionSource implements ValidatingConnectionSource, WebhookConnectionSource
{
    public const TYPE = 'payment';

    /** @var \Closure(): ConnectionTester */
    private \Closure $tester;

    /** @param callable(): ConnectionTester $tester resolved on the first check only */
    public function __construct(private ProviderRegistry $providers, callable $tester)
    {
        $this->tester = \Closure::fromCallable($tester);
    }

    public function schemas(): array
    {
        return array_map(static fn (ProviderManifest $m) => self::schemaOf($m), $this->providers->all());
    }

    public static function schemaOf(ProviderManifest $manifest): ConnectionSchema
    {
        $fields = array_map(static fn (array $f) => new ConnectionField(
            $f['key'],
            match ($f['type']) {
                'secret' => 'string',
                default => $f['type'],
            },
            (bool) ($f['required'] ?? false),
            $f['type'] === 'secret',
            $f['type'] === 'enum' ? array_values(array_map('strval', (array) $f['options'])) : [],
            (string) ($f['label'] ?? ''),
            (string) ($f['help'] ?? ''),
            pattern: (string) ($f['pattern'] ?? ''),
            afterCreate: (bool) ($f['after_create'] ?? false),
            default: $f['default'] ?? null,
            guide: SettingHelp::from($f['guide'] ?? null),
        ), $manifest->configSchema);

        return new ConnectionSchema($manifest->id, self::TYPE, $manifest->sandbox ? ['live', 'test'] : ['live'], array_values($fields), $manifest->name,
            accountField: $manifest->accountField);
    }

    /** A provider that asks for its mode as a setting too takes the connection's environment there, never the other one. */
    public function validate(array $fields, ConnectionSchema $schema, string $environment, ?Connection $current = null): array
    {
        $field = $schema->field('environment');
        $value = $fields['environment'] ?? null;

        return $field === null || $value === null || $value === $environment || ($current !== null && $value === ($current->config()['environment'] ?? null))
            ? []
            : ['environment' => "This connection is of the {$environment} environment; choose the same here."];
    }

    public function check(Connection $connection, ?string $actorId): ?ConnectionCheck
    {
        $health = ($this->tester)()->test($connection->id(), $actorId);

        return new ConnectionCheck($health->ok ? 'active' : 'error', $health->message, array_filter($health->checks, static fn ($v) => is_scalar($v) || $v === null),
            outcome: $health->outcome);
    }

    public function webhookEndpoint(Connection $connection): ?WebhookEndpoint
    {
        $id = $connection->provider();

        if (!$this->providers->has($id) || !$this->providers->manifest($id)->has(ProviderManifest::CAPABILITY_WEBHOOKS)) {
            return null;
        }

        try {
            $provider = $this->providers->webhookProvider($id);
        } catch (\Throwable) {
            // A provider that cannot be built names no events; its address is known all the same.
            $provider = null;
        }

        return WebhookEndpoint::of(WebhookReceiver::ROUTE, $provider, $connection);
    }

    public function deleteBlockers(Connection $connection): array
    {
        if (!Schema::hasTable('afina_payments')) {
            return [];
        }

        $payments = Schema::getConnection()->table('afina_payments')->where('connection_id', $connection->id())->count();

        return $payments === 0 ? [] : ["{$payments} payments refer to it; refunds and payment records need it."];
    }
}
