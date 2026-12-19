<?php

namespace Elcreator\aFina\Finance\Data;

use Elcreator\aFina\Connections\ConnectionException;
use Elcreator\aFina\Connections\ConnectionField;
use Elcreator\aFina\Events\CurrencyTable;
use Elcreator\aFina\Finance\Payments\FinanceConnectionSource;
use Elcreator\aFina\Finance\ProviderException;

/**
 * Immutable description of a payment provider. Pure data: building one makes
 * no network call and enables nothing.
 *
 * A configuration field is `['key' => string, 'type' => string|secret|enum|bool|int,
 * 'label' => translation key, 'required' => bool, 'options' => list<string> (enum),
 * 'help' => translation key, 'pattern' => form of a string or secret value, 'after_create' => bool, 'default' => scalar,
 * 'guide' => map of SettingHelp's arguments]`. Secret fields are write-only. The last four are those of {@see ConnectionField}.
 */
final readonly class ProviderManifest
{
    /** SDK contract major this Finance build implements. */
    public const SDK_MAJOR = 1;

    public const CAPABILITY_CREATE = 'create';
    public const CAPABILITY_WEBHOOKS = 'webhooks';
    /** The provider implements Contracts\Refundable. */
    public const CAPABILITY_REFUND = 'refund';
    /** The provider implements Contracts\RecurringProvider: it bills subscriptions itself. Needs webhooks. */
    public const CAPABILITY_RECURRING = 'recurring';

    /** Capabilities of this SDK version; the other Gate B ones (capture, cancel, ...) are not offered yet. */
    public const CAPABILITIES = [self::CAPABILITY_CREATE, self::CAPABILITY_WEBHOOKS, self::CAPABILITY_REFUND, self::CAPABILITY_RECURRING];

    /** Limit flag: a refund may return less than the capture, and several refunds may follow one capture. */
    public const LIMIT_PARTIAL_REFUND = 'partial_refund';

    /** Limit int >= 1: the longest pause in minutes between status lookups of a pending payment (the provider drops it itself). */
    public const LIMIT_POLL_MAX_MINUTES = 'poll_max_minutes';

    public const WEBHOOK_AUTH = ['none', 'signature', 'status_fetch'];

    private const FIELD_TYPES = ['string', 'secret', 'enum', 'bool', 'int'];
    private const FIELD_KEYS = ['key', 'type', 'label', 'required', 'options', 'help', 'pattern', 'after_create', 'default', 'guide'];

    /**
     * @param list<array<string, mixed>> $configSchema
     * @param list<string> $currencies ISO 4217 codes; empty means not restricted
     * @param list<string> $paymentMethods
     * @param list<string> $capabilities
     * @param array<string, bool|int> $limits partial_capture, multiple_capture, idempotent_mutations, ...
     * @param list<string> $apiVersions
     * @param list<string> $documentation https links
     * @param array<string, list<string>> $methodCurrencies per method code, the currencies it takes (e.g.
     *        `['sepa_debit' => ['EUR']]`); a method missing here or with an empty list takes those of $currencies
     * @param string $accountField the setting that names the account, see ConnectionSchema::$accountField
     */
    public function __construct(
        public string $id,
        public string $name,
        public string $sdkVersion,
        public string $package,
        public string $version,
        public array $configSchema = [],
        public array $currencies = [],
        public array $paymentMethods = [],
        public array $capabilities = [self::CAPABILITY_CREATE],
        public array $limits = [],
        public bool $sandbox = false,
        public string $webhookAuth = 'none',
        public array $apiVersions = [],
        public array $documentation = [],
        public array $methodCurrencies = [],
        public string $accountField = '',
    ) {
        $this->validate();
    }

    public function sdkMajor(): int
    {
        return (int) explode('.', $this->sdkVersion)[0];
    }

    public function has(string $capability): bool
    {
        return in_array($capability, $this->capabilities, true);
    }

    public function supportsRefund(): bool
    {
        return $this->has(self::CAPABILITY_REFUND);
    }

    public function supportsRecurring(): bool
    {
        return $this->has(self::CAPABILITY_RECURRING);
    }

    public function supportsPartialRefund(): bool
    {
        return $this->supportsRefund() && ($this->limits[self::LIMIT_PARTIAL_REFUND] ?? false) === true;
    }

    /** @return list<string> the currencies a method takes; empty means not restricted */
    public function currenciesFor(string $methodCode): array
    {
        $own = $this->methodCurrencies[$methodCode] ?? [];

        return $own !== [] ? array_values($own) : $this->currencies;
    }

    public function supportsCurrency(string $methodCode, string $currency): bool
    {
        $currencies = $this->currenciesFor($methodCode);

        return $currencies === [] || in_array($currency, $currencies, true);
    }

    /** @return list<string> */
    public function secretKeys(): array
    {
        return array_values(array_map(
            static fn (array $field) => $field['key'],
            array_filter($this->configSchema, static fn (array $field) => $field['type'] === 'secret'),
        ));
    }

    private function validate(): void
    {
        $fail = fn (string $why) => throw new ProviderException("Payment provider {$this->id}: {$why}");

        if (!preg_match('/^[a-z][a-z0-9_]{1,63}$/D', $this->id)) {
            throw new ProviderException('A payment provider id is lowercase letters, digits and underscores.');
        }

        foreach (['name' => $this->name, 'package' => $this->package, 'version' => $this->version] as $field => $value) {
            if (trim($value) === '') {
                $fail("{$field} is required.");
            }
        }

        if (!preg_match('/^\d+(\.\d+){0,2}$/D', $this->sdkVersion)) {
            $fail('the SDK version is MAJOR[.MINOR[.PATCH]].');
        }

        foreach ($this->currencies as $currency) {
            if (!is_string($currency) || CurrencyTable::exponent($currency) === null) {
                $fail('unknown currency in the supported list.');
            }
        }

        foreach ($this->methodCurrencies as $method => $currencies) {
            if (!is_string($method) || ($this->paymentMethods !== [] && !in_array($method, $this->paymentMethods, true))) {
                $fail('method currencies name a method the provider does not offer.');
            }

            foreach (is_array($currencies) ? $currencies : [null] as $currency) {
                if (!is_string($currency) || CurrencyTable::exponent($currency) === null
                    || ($this->currencies !== [] && !in_array($currency, $this->currencies, true))) {
                    $fail("method {$method} lists a currency outside the supported list.");
                }
            }
        }

        foreach ($this->capabilities as $capability) {
            if (!in_array($capability, self::CAPABILITIES, true)) {
                $fail('capability ' . (is_string($capability) ? $capability : '?') . ' is not offered by SDK ' . self::SDK_MAJOR . '.');
            }
        }

        if (($this->limits[self::LIMIT_PARTIAL_REFUND] ?? false) !== false && !$this->has(self::CAPABILITY_REFUND)) {
            $fail('partial_refund needs the refund capability.');
        }

        if (array_key_exists(self::LIMIT_POLL_MAX_MINUTES, $this->limits)
            && (!is_int($this->limits[self::LIMIT_POLL_MAX_MINUTES]) || $this->limits[self::LIMIT_POLL_MAX_MINUTES] < 1)) {
            $fail('poll_max_minutes is a whole number of minutes, 1 or more.');
        }

        // Renewals, failed attempts and state changes reach Finance only by notification.
        if ($this->has(self::CAPABILITY_RECURRING) && !$this->has(self::CAPABILITY_WEBHOOKS)) {
            $fail('recurring needs the webhooks capability.');
        }

        if (!in_array($this->webhookAuth, self::WEBHOOK_AUTH, true)) {
            $fail('unknown webhook authentication strategy.');
        }

        if ($this->has(self::CAPABILITY_WEBHOOKS) && $this->webhookAuth === 'none') {
            $fail('webhooks need a signature or status_fetch authentication strategy.');
        }

        foreach ($this->documentation as $link) {
            if (!is_string($link) || !str_starts_with($link, 'https://')) {
                $fail('documentation links are https URLs.');
            }
        }

        $this->validateSchema($fail);
    }

    private function validateSchema(\Closure $fail): void
    {
        $keys = [];

        foreach ($this->configSchema as $field) {
            $key = is_array($field) ? ($field['key'] ?? null) : null;

            if (!is_string($key) || !preg_match('/^[a-z][a-z0-9_]{0,63}$/D', $key) || isset($keys[$key])) {
                $fail('invalid or duplicate configuration key.');
            }

            $keys[$key] = true;

            // Endpoint URLs are not configurable: custom hosts need an administrator allowlist.
            if (!in_array($field['type'] ?? null, self::FIELD_TYPES, true)) {
                $fail("unsupported field type for {$key}.");
            }

            if (array_diff(array_keys($field), self::FIELD_KEYS) !== []) {
                $fail("unknown attribute on field {$key}.");
            }

            // Persisted schema stays plain data: no callbacks, objects or markup.
            array_walk_recursive($field, static function ($value) use ($fail, $key) {
                if (!is_scalar($value) && $value !== null) {
                    $fail("field {$key} holds a non-scalar value.");
                }

                if (is_string($value) && preg_match('/[<>]/', $value)) {
                    $fail("field {$key} holds markup.");
                }
            });

            if (($field['type'] === 'enum') !== isset($field['options'])) {
                $fail("options belong to enum fields only ({$key}).");
            }
        }

        try {
            FinanceConnectionSource::schemaOf($this);
        } catch (ConnectionException $e) {
            $fail($e->getMessage());
        }
    }
}
