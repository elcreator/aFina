<?php

namespace Elcreator\aFina\Guidance;

/**
 * The stable name of a setting as its package declares it, the same on every site: `connection:dolibarr.invoice_on`,
 * `mapping:zoho.payment_account`, `question:aexample.gift_card_tax`. Help, setup checks and the history of settings
 * refer to a setting by it. It names no connection and holds no value: which connection is meant is said beside it.
 *
 * `kind` is the kind of the setting in the settings history, `owner` the provider or connector id (for a question,
 * the package), `key` the field key, the mapping domain or the question. A field inside an object or list field
 * follows its parent after a dot: `connection:dolibarr.routes.tax_code`.
 */
final readonly class SettingId implements \Stringable
{
    public const CONNECTION = 'connection';
    public const MAPPING = 'mapping';
    public const QUESTION = 'question';

    public function __construct(public string $kind, public string $owner, public string $key)
    {
        if (preg_match('/^[a-z][a-z0-9_.]{1,63}$/D', $kind) !== 1 || preg_match('/^[a-z][a-z0-9_]{0,63}$/D', $owner) !== 1
            || preg_match('/^[A-Za-z0-9_.:\-]{1,191}$/D', $key) !== 1) {
            throw new GuidanceException('A setting id is kind:owner.key, such as connection:dolibarr.invoice_on.');
        }
    }

    /** A field of a connection; $inner are the keys of the fields inside a structured one. */
    public static function connection(string $provider, string $field, string ...$inner): self
    {
        return new self(self::CONNECTION, $provider, implode('.', [$field, ...$inner]));
    }

    /** All mappings of one domain, whatever their source key. */
    public static function mapping(string $provider, string $domain): self
    {
        return new self(self::MAPPING, $provider, $domain);
    }

    /** A decision a package asks for that is no stored setting of a connection. */
    public static function question(string $package, string $key): self
    {
        return new self(self::QUESTION, $package, $key);
    }

    public static function parse(string $id): self
    {
        $parts = preg_match('/^([^:]+):([^:.]+)\.(.+)$/Ds', $id, $m) === 1 ? $m : ['', '', '', ''];

        return new self($parts[1], $parts[2], $parts[3]);
    }

    /**
     * The HTML id of its help on a manager page. Everything but a-z and 0-9 is written as `_` and two hex digits,
     * so `-` only separates the parts and two different ids never share an anchor.
     */
    public function anchor(): string
    {
        $encode = static fn (string $part): string => preg_replace_callback(
            '/[^a-z0-9]/',
            static fn (array $m): string => sprintf('_%02x', ord($m[0])),
            $part,
        );

        return 'af-help-' . $encode($this->kind) . '-' . $encode($this->owner) . '-' . $encode($this->key);
    }

    public function __toString(): string
    {
        return $this->kind . ':' . $this->owner . '.' . $this->key;
    }
}
