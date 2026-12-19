<?php

namespace Elcreator\aFina\Connections;

/** What a connection of one provider needs: its type, environments and settings. */
final readonly class ConnectionSchema
{
    /**
     * @param list<string> $environments
     * @param list<ConnectionField> $fields
     * @param string $name translation key (any namespace) or plain text
     * @param bool $deferredAccount the account id is known only after the grant: a connection created without an
     *        account key gets a provisional one, which the provider's package binds once (ConnectionManager::bindAccountKey())
     * @param string $accountPattern the form of the account keys the provider accepts, as ConnectionField::pattern()
     *        reads it; '' takes any key. A provisional (empty) key of a deferred account is exempt.
     * @param string $accountHelp translation key (any namespace) or plain text that describes that form
     * @param string $accountField the required setting that names the account itself (a Stripe account id): a new
     *        connection takes its account key from it, so the form asks once and the two never differ
     */
    public function __construct(
        public string $provider,
        public string $type,
        public array $environments,
        public array $fields,
        public string $name = '',
        public bool $deferredAccount = false,
        public string $accountPattern = '',
        public string $accountHelp = '',
        public string $accountField = '',
    ) {
        $keys = [];

        foreach ($fields as $field) {
            if (!$field instanceof ConnectionField || isset($keys[$field->key])) {
                throw new ConnectionException("Connection schema {$provider}: invalid or duplicate field.");
            }

            $keys[$field->key] = true;
        }

        if ($environments === []) {
            throw new ConnectionException("Connection schema {$provider}: at least one environment is required.");
        }

        if ($accountPattern !== '' && !ConnectionField::validPattern($accountPattern)) {
            throw new ConnectionException("Connection schema {$provider}: the account pattern does not compile.");
        }

        $account = $accountField === '' ? null : $this->field($accountField);

        if ($accountField !== '' && ($account === null || $account->secret || $account->type !== 'string' || !$account->required || $account->boundAfterConnect || $deferredAccount)) {
            throw new ConnectionException("Connection schema {$provider}: the account field is a required public string setting.");
        }
    }

    /** Whether an account key has the form the provider accepts. */
    public function acceptsAccount(string $accountKey): bool
    {
        return $this->accountPattern === '' || preg_match(ConnectionField::pattern($this->accountPattern), $accountKey) === 1;
    }

    public function field(string $key): ?ConnectionField
    {
        foreach ($this->fields as $field) {
            if ($field->key === $key) {
                return $field;
            }
        }

        return null;
    }

    /** Whether a payment provider asks for its mode as a setting too: it is the connection's environment, so nobody is asked twice. */
    public function repeatsEnvironment(): bool
    {
        $field = $this->field('environment');

        return $this->type === 'payment' && $field !== null && !$field->secret && $field->type === 'enum' && array_diff($this->environments, $field->options) === [];
    }

    /**
     * The settings with that mode filled in when it was left out.
     *
     * @param array<array-key, mixed> $config
     * @return array<array-key, mixed>
     */
    public function withEnvironment(array $config, string $environment): array
    {
        return $this->repeatsEnvironment() && in_array($config['environment'] ?? null, [null, ''], true) ? ['environment' => $environment] + $config : $config;
    }

    /** @return list<ConnectionField> */
    public function publicFields(): array
    {
        return array_values(array_filter($this->fields, static fn (ConnectionField $f) => !$f->secret));
    }

    /** @return list<ConnectionField> */
    public function secretFields(): array
    {
        return array_values(array_filter($this->fields, static fn (ConnectionField $f) => $f->secret));
    }

    /** @return list<string> */
    public function secretKeys(): array
    {
        return array_map(static fn (ConnectionField $f) => $f->key, $this->secretFields());
    }

    /** @return list<string> */
    public function requiredSecretKeys(): array
    {
        return array_values(array_map(static fn (ConnectionField $f) => $f->key, array_filter($this->secretFields(), static fn (ConnectionField $f) => $f->required)));
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'provider' => $this->provider,
            'type' => $this->type,
            'name' => $this->name,
            'environments' => $this->environments,
            'deferred_account' => $this->deferredAccount,
            'fields' => array_map(static fn (ConnectionField $f) => $f->toArray(), $this->fields),
        ] + ($this->accountPattern === '' ? [] : ['account_pattern' => $this->accountPattern, 'account_help' => $this->accountHelp])
            + ($this->accountField === '' ? [] : ['account_field' => $this->accountField]);
    }
}
