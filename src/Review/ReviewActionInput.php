<?php

namespace Elcreator\aFina\Review;

use Elcreator\aFina\Security\SecretMask;

/**
 * One field an operator fills in before a review action runs (a channel, a date, a consent flag). The kernel only
 * checks the shape of the value; whether the value makes sense is the package's call (it refuses with ReviewException).
 */
final readonly class ReviewActionInput
{
    public const TYPES = ['text', 'enum', 'date', 'bool'];
    public const DEFAULT_MAX_LENGTH = 200;
    public const MAX_OPTIONS = 50;

    /**
     * @param string $key same form as a review action key, starting with a letter
     * @param string $type text|enum|date|bool
     * @param string $label a translation key of the package or plain text
     * @param list<string> $options the allowed values of an enum
     * @param string $help a hint (a translation key or plain text), empty for none
     * @param int $maxLength the longest text, in characters
     */
    public function __construct(
        public string $key,
        public string $type = 'text',
        public string $label = '',
        public bool $required = false,
        public array $options = [],
        public string $help = '',
        public int $maxLength = self::DEFAULT_MAX_LENGTH,
    ) {
        if (!ReviewAction::validKey($key)) {
            throw new \InvalidArgumentException('A review action input key is 1 to ' . ReviewAction::MAX_KEY_BYTES . ' ASCII letters, digits, dots, dashes and underscores.');
        }

        // PHP turns a numeric array key into an integer, so such a field could not be told from a list.
        if (!ctype_alpha($key[0])) {
            throw new \InvalidArgumentException("The review action input key {$key} must start with a letter.");
        }

        if (!in_array($type, self::TYPES, true)) {
            throw new \InvalidArgumentException("The review action input {$key} has an unknown type; use " . implode(', ', self::TYPES) . '.');
        }

        if (trim($label) === '') {
            throw new \InvalidArgumentException("The review action input {$key} needs a label.");
        }

        if ($type === 'enum') {
            if ($options === [] || count($options) > self::MAX_OPTIONS || array_filter($options, static fn ($o) => !is_string($o) || $o === '') !== []) {
                throw new \InvalidArgumentException("The enum input {$key} needs 1 to " . self::MAX_OPTIONS . ' non-empty string options.');
            }

            foreach ($options as $option) {
                if (trim($option) !== $option || preg_match('/[\x00-\x1F\x7F]/', $option) === 1 || !mb_check_encoding($option, 'UTF-8')) {
                    throw new \InvalidArgumentException("The enum input {$key} has an option with surrounding spaces or control characters, which a submitted value could never match.");
                }
            }
        } elseif ($options !== []) {
            throw new \InvalidArgumentException("Only an enum input takes options ({$key}).");
        }

        if ($maxLength < 1 || $maxLength > 2000) {
            throw new \InvalidArgumentException("The input {$key} takes 1 to 2000 characters.");
        }
    }

    /** @param self|array{key: string, type?: string, label: string, required?: bool, options?: list<string>, help?: string, max_length?: int} $input */
    public static function from(self|array $input): self
    {
        if ($input instanceof self) {
            return $input;
        }

        return new self(
            (string) ($input['key'] ?? ''),
            (string) ($input['type'] ?? 'text'),
            (string) ($input['label'] ?? ''),
            ($input['required'] ?? false) === true,
            array_values((array) ($input['options'] ?? [])),
            (string) ($input['help'] ?? ''),
            (int) ($input['max_length'] ?? $input['maxLength'] ?? self::DEFAULT_MAX_LENGTH),
        );
    }

    /**
     * Checks and normalises a submitted value: text, enum and date come back as strings, bool as bool.
     * The message never repeats the value.
     *
     * @throws \InvalidArgumentException
     */
    public function validate(mixed $value): string|bool
    {
        if ($this->type === 'bool') {
            $flag = is_bool($value) ? $value : (is_scalar($value) ? filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) : null);

            return $flag ?? throw new \InvalidArgumentException("{$this->key} is true or false.");
        }

        if (!is_string($value) && !is_int($value) && !is_float($value)) {
            throw new \InvalidArgumentException("{$this->key} is a single value.");
        }

        $value = trim((string) $value);

        if (preg_match('/[\x00-\x1F\x7F]/', $value) === 1 || !mb_check_encoding($value, 'UTF-8')) {
            throw new \InvalidArgumentException("{$this->key} has control characters.");
        }

        if ($value === '' && $this->required) {
            throw new \InvalidArgumentException("{$this->key} is required.");
        }

        if ($value === '') {
            return '';
        }

        return match ($this->type) {
            'enum' => in_array($value, $this->options, true) ? $value : throw new \InvalidArgumentException("{$this->key} is one of: " . implode(', ', $this->options) . '.'),
            'date' => self::realDate($value) ? $value : throw new \InvalidArgumentException("{$this->key} is a real date as YYYY-MM-DD."),
            default => mb_strlen($value) <= $this->maxLength ? $value : throw new \InvalidArgumentException("{$this->key} is at most {$this->maxLength} characters."),
        };
    }

    private static function realDate(string $value): bool
    {
        return preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $value, $m) === 1 && checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
    }

    /** @return array{key: string, type: string, label: string, required: bool, options: list<string>, help: string, max_length: int} */
    public function toArray(): array
    {
        return [
            'key' => $this->key,
            'type' => $this->type,
            'label' => SecretMask::redact($this->label, 200),
            'required' => $this->required,
            'options' => $this->options,
            'help' => SecretMask::redact($this->help, 500),
            'max_length' => $this->maxLength,
        ];
    }
}
