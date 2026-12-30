<?php

namespace Elcreator\aFina\Review;

use Elcreator\aFina\Addresses\Countries;
use Elcreator\aFina\Delivery\Remedy;

/**
 * One field an operator fills in before a review action runs (a channel, a date, a consent flag). The kernel only
 * checks the shape of the value; whether the value makes sense is the package's call (it refuses with ReviewException).
 */
final readonly class ReviewActionInput
{
    public const TYPES = ['text', 'enum', 'date', 'bool', 'number', 'country'];
    public const DEFAULT_MAX_LENGTH = 200;
    public const MAX_OPTIONS = 50;
    /** Digits before and after the point of a number. */
    public const MAX_DIGITS = 18;
    public const MAX_SCALE = 12;

    /**
     * @param string $key same form as a review action key, starting with a letter
     * @param string $type text|enum|date|bool|number|country; a country is chosen by name and comes back as its two-letter code
     * @param string $label a translation key of the package or plain text
     * @param list<string> $options the allowed values of an enum
     * @param string $help a hint (a translation key or plain text), empty for none
     * @param int $maxLength the longest text, in characters
     * @param int|null $scale the most decimals of a number, 0 for a whole one; the value comes back with exactly so many.
     *        null takes up to MAX_SCALE and keeps them as typed
     * @param string|null $min the smallest number, as a decimal string; null for no limit
     * @param string|null $max the largest one
     */
    public function __construct(
        public string $key,
        public string $type = 'text',
        public string $label = '',
        public bool $required = false,
        public array $options = [],
        public string $help = '',
        public int $maxLength = self::DEFAULT_MAX_LENGTH,
        public ?int $scale = null,
        public ?string $min = null,
        public ?string $max = null,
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

        if ($type !== 'number' && ($scale !== null || $min !== null || $max !== null)) {
            throw new \InvalidArgumentException("Only a number input takes scale, min and max ({$key}).");
        }

        if ($scale !== null && ($scale < 0 || $scale > self::MAX_SCALE)) {
            throw new \InvalidArgumentException("The number input {$key} has 0 to " . self::MAX_SCALE . ' decimals.');
        }

        foreach ([$min, $max] as $limit) {
            if ($limit !== null && self::decimal($limit, $scale) === null) {
                throw new \InvalidArgumentException("The limits of the number input {$key} are decimal strings within its scale.");
            }
        }

        if ($min !== null && $max !== null && self::compare($min, $max) > 0) {
            throw new \InvalidArgumentException("The smallest value of the number input {$key} is above the largest.");
        }
    }

    /** @param self|array{key: string, type?: string, label: string, required?: bool, options?: list<string>, help?: string, max_length?: int, scale?: int, min?: string|int, max?: string|int} $input */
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
            isset($input['scale']) ? (int) $input['scale'] : null,
            self::limit($input['min'] ?? null),
            self::limit($input['max'] ?? null),
        );
    }

    private static function limit(mixed $value): ?string
    {
        return $value === null || is_string($value) || is_int($value) ? ($value === null ? null : (string) $value)
            : throw new \InvalidArgumentException('A limit of a number input is a decimal string.');
    }

    /**
     * Checks and normalises a submitted value: text, enum, date, number and country come back as strings, bool as bool.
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

        if ($this->type === 'number' && is_float($value)) {
            throw new \InvalidArgumentException("{$this->key} is a number: pass it as a string such as \"12.50\".");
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
            'number' => $this->number($value),
            'country' => Countries::code($value) ?? throw new \InvalidArgumentException("{$this->key} is a two-letter country code such as SK, or the name of one country."),
            default => mb_strlen($value) <= $this->maxLength ? $value : throw new \InvalidArgumentException("{$this->key} is at most {$this->maxLength} characters."),
        };
    }

    private function number(string $value): string
    {
        $number = self::decimal($value, $this->scale) ?? throw new \InvalidArgumentException("{$this->key} is a " . ($this->scale === 0 ? 'whole number.'
            : 'number with a point and at most ' . ($this->scale ?? self::MAX_SCALE) . ' decimals, such as 12.5.'));

        if ($this->min !== null && self::compare($number, $this->min) < 0) {
            throw new \InvalidArgumentException("{$this->key} is at least {$this->min}.");
        }

        if ($this->max !== null && self::compare($number, $this->max) > 0) {
            throw new \InvalidArgumentException("{$this->key} is at most {$this->max}.");
        }

        return $number;
    }

    /** The number without leading zeros, filled up to $scale decimals; null when it is none or has more. Never rounded. */
    private static function decimal(string $value, ?int $scale): ?string
    {
        if (preg_match('/^(-?)(\d{1,' . self::MAX_DIGITS . '})(?:\.(\d{1,' . self::MAX_SCALE . '}))?$/D', $value, $m) !== 1 || strlen($m[3] ?? '') > ($scale ?? self::MAX_SCALE)) {
            return null;
        }

        $fraction = str_pad($m[3] ?? '', $scale ?? 0, '0');
        $number = (ltrim($m[2], '0') ?: '0') . ($fraction === '' ? '' : '.' . $fraction);

        return ($m[1] === '-' && trim($number, '0.') !== '' ? '-' : '') . $number;
    }

    /** Two valid numbers as strings: neither a float nor bcmath. */
    private static function compare(string $a, string $b): int
    {
        // the same width, so that the order of the text is the order of the numbers
        $wide = static function (string $number): string {
            [$whole, $fraction] = explode('.', ltrim($number, '-')) + [1 => ''];

            return str_pad($whole, self::MAX_DIGITS, '0', STR_PAD_LEFT) . str_pad($fraction, self::MAX_SCALE, '0');
        };
        $below = static fn (string $number): bool => $number[0] === '-' && trim($number, '-0.') !== '';

        return match (true) {
            $below($a) !== $below($b) => $below($a) ? -1 : 1,
            $below($a) => strcmp($wide($b), $wide($a)),
            default => strcmp($wide($a), $wide($b)),
        };
    }

    private static function realDate(string $value): bool
    {
        return preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $value, $m) === 1 && checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
    }

    /** @return array{key: string, type: string, label: string, required: bool, options: list<string>, help: string, max_length: int, scale?: int, min?: string, max?: string} the last three only when set */
    public function toArray(): array
    {
        return [
            'key' => $this->key,
            'type' => $this->type,
            'label' => Remedy::shown($this->label, 200),
            'required' => $this->required,
            'options' => $this->options,
            'help' => Remedy::shown($this->help, 500),
            'max_length' => $this->maxLength,
        ] + array_filter(['scale' => $this->scale, 'min' => $this->min, 'max' => $this->max], static fn ($v) => $v !== null);
    }
}
