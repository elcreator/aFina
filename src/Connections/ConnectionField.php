<?php

namespace Elcreator\aFina\Connections;

/**
 * One setting of a connection, as a provider or connector manifest declares it. A secret field
 * is write-only: its value goes to the encrypted credentials, never to `config`.
 */
final readonly class ConnectionField
{
    public const TYPES = ['string', 'text', 'bool', 'int', 'enum'];

    /** Longest accepted string value of a public field. */
    public const MAX_LENGTH = 2000;

    /** Longest accepted secret value. */
    public const MAX_SECRET_LENGTH = 8192;

    /**
     * @param string $type string|text|bool|int|enum; a secret is a string or text with $secret set
     * @param list<string> $options the values of an enum
     * @param string $label translation key (any namespace) or plain text
     */
    public function __construct(
        public string $key,
        public string $type = 'string',
        public bool $required = false,
        public bool $secret = false,
        public array $options = [],
        public string $label = '',
        public string $help = '',
    ) {
        if (!preg_match('/^[a-z][a-z0-9_]{0,63}$/D', $key)) {
            throw new ConnectionException('A connection field key is lowercase letters, digits and underscores.');
        }

        if (!in_array($type, self::TYPES, true) || ($secret && !in_array($type, ['string', 'text'], true))) {
            throw new ConnectionException("Unsupported type for connection field {$key}.");
        }

        if (($type === 'enum') !== ($options !== [])) {
            throw new ConnectionException("Options belong to enum fields only ({$key}).");
        }
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'key' => $this->key,
            'type' => $this->type,
            'required' => $this->required,
            'secret' => $this->secret,
            'options' => $this->options,
            'label' => $this->label,
            'help' => $this->help,
        ];
    }
}
