<?php

namespace Elcreator\aFina\Documents\Issuers;

use Elcreator\aFina\Commerce\OrderCustomer;
use Elcreator\aFina\Commerce\OrderLine;
use Elcreator\aFina\Commerce\OrderSnapshot;

/**
 * The rules of `document_issuers.rules` for one environment: an ordered list of
 * `['match' => ['country' => ['SK', 'CZ'], 'buyer' => 'business'], 'provider' => 'fakturoid']`, first match wins.
 * Any mistake makes the whole list unusable ({@see $errors}): leaving out a rule would send its orders to another
 * service without a word.
 */
final readonly class IssuerRules
{
    /**
     * `country` is the payer's country, or the delivery country when the order has no payer's country.
     * `billing_country` is the payer's country only.
     * `delivery_country` is where the goods go, or the payer's country when nothing is shipped.
     */
    public const FIELDS = ['country', 'billing_country', 'delivery_country', 'buyer', 'currency', 'domain'];

    public const BUSINESS = 'business';
    public const CONSUMER = 'consumer';

    /** Any value, but a known one. */
    public const ANY = '*';

    /**
     * @param list<array{match: array<string, list<string>>, provider: string}> $rules
     * @param list<string> $errors what is wrong, for the operator
     * @param list<array{rule: mixed, valid: bool, error: ?string}> $entries every rule as listed, also of an unusable
     *        list; `rule` is in the form of $rules where it is valid
     */
    private function __construct(public array $rules, public array $errors, public array $entries = [])
    {
    }

    /**
     * @param mixed $configured the whole setting: rules by environment
     * @param list<string> $providers the registered issuers
     */
    public static function fromConfig(mixed $configured, string $environment, array $providers): self
    {
        $configured ??= [];

        if (!is_array($configured)) {
            return new self([], ['the setting is not a list of rules by environment (live, test)']);
        }

        // Also for the other environment: rules under a mistyped one would apply nowhere.
        if (($unknown = array_diff(array_map('strval', array_keys($configured)), ['live', 'test'])) !== []) {
            return new self([], ['rules are listed under live and test, not under ' . implode(', ', $unknown)]);
        }

        $list = $configured[$environment] ?? [];

        if (!is_array($list) || !array_is_list($list)) {
            return new self([], ["{$environment} is not a list of rules"]);
        }

        $rules = [];
        $errors = [];
        $entries = [];
        // Rule number by provider. Another provider may follow: it gets the orders this one refuses (IssuerAnswer::no()).
        $all = [];

        foreach ($list as $index => $rule) {
            $number = $index + 1;

            try {
                $rules[] = $rule = self::rule($rule, $providers);
            } catch (\InvalidArgumentException $e) {
                $errors[] = "rule {$number}: {$e->getMessage()}";
                $entries[] = ['rule' => $rule, 'valid' => false, 'error' => $e->getMessage()];

                continue;
            }

            $provider = $rule['provider'];
            $error = isset($all[$provider]) ? "never applies, because rule {$all[$provider]} already offers every order to {$provider}" : null;
            $entries[] = ['rule' => $rule, 'valid' => true, 'error' => $error];

            if ($error !== null) {
                $errors[] = "rule {$number} {$error}";
            } elseif (self::matchesAll($rule['match'])) {
                $all[$provider] = $number;
            }
        }

        return new self($errors === [] ? $rules : [], $errors, $entries);
    }

    /**
     * Whether the conditions hold for the facts of an order.
     *
     * @param array<string, list<string>> $match
     * @param array<string, string|null> $facts see facts()
     * @return bool|string true, false, or the field whose missing value would decide it
     */
    public static function matches(array $match, array $facts): bool|string
    {
        $missing = null;

        foreach ($match as $field => $values) {
            $fact = $facts[$field];

            if ($fact === null) {
                $missing ??= $field;
            } elseif ($values !== [self::ANY] && !in_array($fact, $values, true)) {
                return false;
            }
        }

        return $missing ?? true;
    }

    /**
     * What the rules look at; null is not known.
     *
     * @return array<string, string|null>
     */
    public static function facts(OrderSnapshot $order): array
    {
        $digital = self::digital($order);
        $delivery = $order->shipping['country'] ?? null;
        // Nothing goes to an address that a digital order still carries.
        $delivery = !$digital && is_string($delivery) ? self::country($delivery) : null;
        $billing = $order->billingAddress;
        // A payer's country the shop stored as free text is still the payer's: the delivery country would be a guess.
        $country = $billing?->country ?? (trim((string) $billing?->countryText) !== '' ? null : $delivery);
        $domain = strtolower(trim((string) $order->domain));

        return [
            'country' => $country,
            'billing_country' => $billing?->country,
            'delivery_country' => $digital ? $country : $delivery,
            'buyer' => $order->customer === null ? null : ($order->customer->type === OrderCustomer::COMPANY ? self::BUSINESS : self::CONSUMER),
            'currency' => strtoupper($order->currency),
            'domain' => $domain === '' ? null : $domain,
        ];
    }

    /** Known to ship nothing. An order can get a shipped line after the checkout stored that it needs no delivery. */
    private static function digital(OrderSnapshot $order): bool
    {
        return $order->deliveryRequired === false
            && array_filter($order->lines, static fn (OrderLine $line) => $line->requiresShipping) === [];
    }

    /**
     * @param list<string> $providers
     * @return array{match: array<string, list<string>>, provider: string}
     */
    private static function rule(mixed $rule, array $providers): array
    {
        if (!is_array($rule)) {
            throw new \InvalidArgumentException('a rule is an array with match and provider');
        }

        if (($unknown = array_diff(array_map('strval', array_keys($rule)), ['match', 'provider'])) !== []) {
            throw new \InvalidArgumentException('unknown keys ' . implode(', ', $unknown) . '; a rule has match and provider');
        }

        $provider = $rule['provider'] ?? null;

        if (!is_string($provider) || !in_array($provider, $providers, true)) {
            throw new \InvalidArgumentException((is_string($provider) && $provider !== '' ? "{$provider} is not a service that issues documents here" : 'it names no provider')
                . '; known: ' . ($providers === [] ? 'none' : implode(', ', $providers)));
        }

        $match = $rule['match'] ?? [];

        if (!is_array($match) || ($match !== [] && array_is_list($match))) {
            throw new \InvalidArgumentException('match is a map of fields (' . implode(', ', self::FIELDS) . ')');
        }

        $normalized = [];

        foreach ($match as $field => $values) {
            if (!in_array($field, self::FIELDS, true)) {
                throw new \InvalidArgumentException("unknown field {$field}; known: " . implode(', ', self::FIELDS));
            }

            $values = is_array($values) ? array_values($values) : [$values];

            if ($values === []) {
                throw new \InvalidArgumentException("{$field} has no value");
            }

            $normalized[$field] = array_values(array_unique(array_map(static fn (mixed $value) => self::value($field, $value), $values)));

            if (count($normalized[$field]) > 1 && in_array(self::ANY, $normalized[$field], true)) {
                throw new \InvalidArgumentException("{$field} lists * beside other values");
            }
        }

        return ['match' => $normalized, 'provider' => $provider];
    }

    private static function value(string $field, mixed $value): string
    {
        $value = is_string($value) ? trim($value) : '';

        if ($value === self::ANY) {
            return $value;
        }

        [$value, $valid, $what] = match ($field) {
            'country', 'billing_country', 'delivery_country' => [strtoupper($value), self::country($value) !== null, 'two-letter country codes such as SK'],
            'currency' => [strtoupper($value), preg_match('/^[A-Z]{3}$/iD', $value) === 1, 'three-letter currency codes such as EUR'],
            'buyer' => [strtolower($value), in_array(strtolower($value), [self::BUSINESS, self::CONSUMER], true), 'business or consumer'],
            default => [strtolower($value), $value !== '', 'the domain keys orders carry'],
        };

        return $valid ? $value : throw new \InvalidArgumentException("{$field} takes {$what}, or *");
    }

    private static function country(string $value): ?string
    {
        return preg_match('/^[A-Z]{2}$/iD', trim($value)) === 1 ? strtoupper(trim($value)) : null;
    }

    /** @param array<string, list<string>> $match */
    private static function matchesAll(array $match): bool
    {
        foreach ($match as $field => $values) {
            // `*` never leaves an order to a later rule: a missing value waits for a person.
            if ($values !== [self::ANY] && !($field === 'buyer' && count($values) === 2)) {
                return false;
            }
        }

        return true;
    }
}
