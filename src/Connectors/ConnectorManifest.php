<?php

namespace Elcreator\aFina\Connectors;

use Elcreator\aFina\Connections\ConnectionException;
use Elcreator\aFina\Connections\ConnectionField;
use Elcreator\aFina\Connections\ConnectorConnectionSource;
use Elcreator\aFina\Operations\OperationClass;
use Elcreator\aFina\Operations\OperationDescriptor;

/**
 * Immutable, validated description of a connector. Pure data: building one
 * performs no network calls and creates no connection.
 *
 * A settings field is `['key' => string, 'type' => 'string|text|bool|int|select',
 * 'label' => translation key, 'required' => bool, 'help' => translation key, 'options' => list<string> (select),
 * 'pattern' => form of a string value, 'after_create' => bool, 'default' => scalar,
 * 'guide' => map of SettingHelp's arguments]`; secret fields are write-only. The last four are those of {@see ConnectionField}.
 *
 * The connector class may have a `public static function validateSettings(array $fields, string $environment): array`
 * that checks the public settings before they are stored, as ValidatingConnectionSource::validate() does.
 */
final class ConnectorManifest
{
    public const SCHEMA_VERSION = 1;
    private const FIELD_TYPES = ['string', 'text', 'bool', 'int', 'select'];

    /**
     * @param list<string> $domains
     * @param list<array<string, mixed>> $publicSettings
     * @param list<array<string, mixed>> $secretSettings
     * @param array<string, array{class: string|OperationClass, scopes: list<string>, money?: string}> $operations class is an OperationClass value or case name; money (refund or capture) only on a financial_write operation
     * @param list<string> $environments
     * @param class-string<ConnectorInterface> $connectorClass
     * @param string $accountPattern the form of the account keys, see ConnectionSchema::$accountPattern
     * @param string $accountHelp translation key or text that describes it
     */
    public function __construct(
        public readonly string $id,
        public readonly string $labelKey,
        public readonly string $package,
        public readonly string $version,
        public readonly string $type,
        public readonly array $domains,
        public readonly array $publicSettings,
        public readonly array $secretSettings,
        public readonly array $operations,
        public readonly array $environments,
        public readonly string $connectorClass,
        public readonly int $schemaVersion = self::SCHEMA_VERSION,
        public readonly string $accountPattern = '',
        public readonly string $accountHelp = '',
    ) {
        $this->validate();
    }

    /** @return list<string> */
    public function secretKeys(): array
    {
        return array_column($this->secretSettings, 'key');
    }

    private function validate(): void
    {
        if (!preg_match('/^[a-z][a-z0-9_]{1,63}$/', $this->id)) {
            throw new InvalidManifestException('Connector id must be lowercase letters, digits and underscores.');
        }

        foreach (['labelKey' => $this->labelKey, 'package' => $this->package, 'version' => $this->version, 'type' => $this->type] as $name => $value) {
            if (trim($value) === '') {
                throw new InvalidManifestException("Connector {$this->id}: {$name} is required.");
            }
        }

        if ($this->schemaVersion !== self::SCHEMA_VERSION) {
            throw new InvalidManifestException("Connector {$this->id}: unsupported schema version {$this->schemaVersion}.");
        }

        if ($this->environments === [] || array_filter($this->environments, static fn ($e) => !is_string($e) || $e === '')) {
            throw new InvalidManifestException("Connector {$this->id}: at least one environment is required.");
        }

        $keys = [];

        foreach ([...$this->publicSettings, ...$this->secretSettings] as $field) {
            $key = $field['key'] ?? null;

            if (!is_string($key) || !preg_match('/^[a-z][a-z0-9_]*$/', $key) || isset($keys[$key])) {
                throw new InvalidManifestException("Connector {$this->id}: invalid or duplicate settings key.");
            }

            if (!in_array($field['type'] ?? null, self::FIELD_TYPES, true)) {
                throw new InvalidManifestException("Connector {$this->id}: unknown field type for {$key}.");
            }

            $keys[$key] = true;
        }

        try {
            ConnectorConnectionSource::schemaOf($this);
        } catch (ConnectionException $e) {
            throw new InvalidManifestException("Connector {$this->id}: {$e->getMessage()}");
        }

        foreach ($this->operations as $name => $operation) {
            $class = $operation['class'] ?? null;
            $scopes = $operation['scopes'] ?? null;

            if (
                !is_string($name) || $name === ''
                || !($class instanceof OperationClass || (is_string($class) && OperationClass::parse($class) !== null))
                || !is_array($scopes) || $scopes === []
                || array_filter($scopes, static fn ($s) => !is_string($s) || trim($s) === '') !== []
            ) {
                throw new InvalidManifestException("Connector {$this->id}: invalid operation declaration.");
            }

            $money = $operation['money'] ?? null;

            if ($money !== null && (
                !in_array($money, OperationDescriptor::MONEY_KINDS, true)
                || ($class instanceof OperationClass ? $class : OperationClass::parse($class)) !== OperationClass::FINANCIAL_WRITE
            )) {
                throw new InvalidManifestException("Connector {$this->id}: operation {$name} declares money as refund or capture, and only on a financial_write operation.");
            }
        }

        if (!class_exists($this->connectorClass) || !is_subclass_of($this->connectorClass, ConnectorInterface::class)) {
            throw new InvalidManifestException("Connector {$this->id}: connector class must implement " . ConnectorInterface::class . '.');
        }
    }
}
