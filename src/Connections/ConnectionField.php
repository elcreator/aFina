<?php

namespace Elcreator\aFina\Connections;

use Elcreator\aFina\Guidance\SettingHelp;

/**
 * One setting of a connection, as a provider or connector manifest declares it. A secret field
 * is write-only: its value goes to the encrypted credentials, never to `config`.
 *
 * A `list` or `object` field holds a structured value: a list whose items follow $items (scalars
 * when null), or an object whose keys follow $fields (any keys when empty). Neither may be secret,
 * nor may anything inside them. A field bound after connect is one the provider's package fills
 * in after the connection is made (an organization chosen after OAuth): config sync leaves a
 * stored value alone, and it is never required up front. Such a string field may also take its values from the
 * provider once connected ($choicesAfterConnect, see ChoicesProvidingConnectionSource): the form offers them and a
 * saved value must be one of them.
 */
final readonly class ConnectionField
{
    public const TYPES = ['string', 'text', 'bool', 'int', 'enum', 'list', 'object'];

    public const STRUCTURED = ['list', 'object'];

    /** Longest accepted string value of a public field. */
    public const MAX_LENGTH = 2000;

    /** Longest accepted secret value. */
    public const MAX_SECRET_LENGTH = 8192;

    /** Largest accepted structured value, as JSON. */
    public const MAX_STRUCTURED_BYTES = 16384;

    /** Deepest accepted nesting of a structured value. */
    public const MAX_DEPTH = 8;

    /**
     * Required secrets that exist only once the service knows the connection's webhook address. Payment providers and
     * connectors released before $afterCreate declare them without it.
     */
    private const AFTER_CREATE_SECRETS = ['webhook_secret', 'signing_secret'];

    /** Longest accepted value pattern. */
    public const MAX_PATTERN_LENGTH = 500;

    /**
     * @param string $type string|text|bool|int|enum|list|object; a secret is a string or text with $secret set
     * @param list<string> $options the values of an enum
     * @param string $label translation key (any namespace) or plain text
     * @param bool $boundAfterConnect filled in by the package after connecting; config sync keeps a stored value
     * @param ?ConnectionField $items the items of a list; null takes any scalar
     * @param list<ConnectionField> $fields the keys of an object; empty takes any key
     * @param string $pattern the form a string value must have (see pattern()); '' takes any text
     * @param bool $afterCreate known only once the connection exists (a webhook's signing secret or id): the add form shows it
     *        disabled, and creating a connection never insists on it
     * @param string|int|bool|null $default what the package uses while nothing is stored; the form starts with it
     * @param bool $choicesAfterConnect the package lists the allowed values once the connection is made; string and bound after connect only
     * @param ?SettingHelp $guide what the owner should know to decide, shown under the field; $help stays the one-line hint
     */
    public function __construct(
        public string $key,
        public string $type = 'string',
        public bool $required = false,
        public bool $secret = false,
        public array $options = [],
        public string $label = '',
        public string $help = '',
        public bool $boundAfterConnect = false,
        public ?ConnectionField $items = null,
        public array $fields = [],
        public string $pattern = '',
        public bool $choicesAfterConnect = false,
        public bool $afterCreate = false,
        public string|int|bool|null $default = null,
        public ?SettingHelp $guide = null,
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

        if ($default !== null && ($secret || $boundAfterConnect || !match ($type) {
            'bool' => is_bool($default),
            'int' => is_int($default),
            'enum' => is_string($default) && in_array($default, $options, true),
            'string', 'text' => is_string($default),
            default => false,
        })) {
            throw new ConnectionException("The default of connection field {$key} does not fit it.");
        }

        if ($type === 'enum' && $guide !== null && array_diff(array_map(strval(...), array_keys($guide->choices)), $options) !== []) {
            throw new ConnectionException("The help of connection field {$key} explains a choice it does not offer.");
        }

        if ($secret && $boundAfterConnect) {
            throw new ConnectionException("A secret is never bound after connect ({$key}).");
        }

        if ($items !== null && ($type !== 'list' || $items->secret)) {
            throw new ConnectionException("Items belong to list fields only and are never secret ({$key}).");
        }

        if ($items?->choicesAfterConnect) {
            throw new ConnectionException("Choices after connect belong to top-level fields only ({$key}).");
        }

        if ($fields !== [] && $type !== 'object') {
            throw new ConnectionException("Fields belong to object fields only ({$key}).");
        }

        if ($pattern !== '' && ($type !== 'string' || !self::validPattern($pattern))) {
            throw new ConnectionException("A pattern belongs to string fields only and must compile ({$key}).");
        }

        if ($choicesAfterConnect && ($type !== 'string' || !$boundAfterConnect)) {
            throw new ConnectionException("Choices after connect belong to string fields bound after connect only ({$key}).");
        }

        $keys = [];

        foreach ($fields as $field) {
            if (!$field instanceof self || $field->secret || isset($keys[$field->key])) {
                throw new ConnectionException("Object field {$key}: invalid, secret or duplicate field.");
            }

            if ($field->choicesAfterConnect) {
                throw new ConnectionException("Choices after connect belong to top-level fields only ({$key}).");
            }

            $keys[$field->key] = true;
        }
    }

    /** Whether the value is known only once the connection exists. */
    public function entersAfterCreate(): bool
    {
        return $this->afterCreate || ($this->secret && in_array($this->key, self::AFTER_CREATE_SECRETS, true));
    }

    /** Whether a value has the field's form; any value when the field has no pattern. */
    public function accepts(string $value): bool
    {
        return $this->pattern === '' || preg_match(self::pattern($this->pattern), $value) === 1;
    }

    /**
     * The PCRE of a declared pattern. A pattern is written without delimiters or anchors and matches the whole value;
     * it is also the `pattern` attribute of the form's input, which browsers compile as a JavaScript `v`-mode regex,
     * so it keeps to what both read alike (inside a class, escape `-` and the other set punctuators: `[a-z0-9_\-]`).
     */
    public static function pattern(string $pattern): string
    {
        // Parentheses as delimiters nest, so the pattern needs no escaping of its own.
        return '(^(?:' . $pattern . ')$)Du';
    }

    public static function validPattern(string $pattern): bool
    {
        if ($pattern === '' || strlen($pattern) > self::MAX_PATTERN_LENGTH) {
            return false;
        }

        // A pattern that does not compile is a refusal here, not a PHP warning.
        set_error_handler(static fn (): bool => true);

        try {
            return preg_match(self::pattern($pattern), '') !== false;
        } finally {
            restore_error_handler();
        }
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        // The K43 keys only when set, so the shape of a plain field stays as it was.
        return [
            'key' => $this->key,
            'type' => $this->type,
            'required' => $this->required,
            'secret' => $this->secret,
            'options' => $this->options,
            'label' => $this->label,
            'help' => $this->help,
        ] + ($this->boundAfterConnect ? ['bound_after_connect' => true] : [])
            + ($this->items === null ? [] : ['items' => $this->items->toArray()])
            + ($this->fields === [] ? [] : ['fields' => array_map(static fn (self $f) => $f->toArray(), $this->fields)])
            + ($this->pattern === '' ? [] : ['pattern' => $this->pattern])
            + ($this->choicesAfterConnect ? ['choices_after_connect' => true] : [])
            + ($this->entersAfterCreate() ? ['after_create' => true] : [])
            + ($this->default === null ? [] : ['default' => $this->default])
            + ($this->guide === null ? [] : ['guide' => $this->guide->toArray()]);
    }
}
