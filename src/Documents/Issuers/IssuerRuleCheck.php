<?php

namespace Elcreator\aFina\Documents\Issuers;

/**
 * What a correct list of rules may still get wrong, for the manager's warnings: rules no order reaches and buyers no
 * rule matches. Looks at the rules only, not at what a service refuses.
 */
final class IssuerRuleCheck
{
    /** The service of the rule was already offered every order the rule matches. */
    public const COVERED = 'covered';
    /** `country` and `billing_country` name different countries. */
    public const CONTRADICTS = 'contradicts';
    /** Too many combinations to look at, so the rule may be never used. */
    public const UNCHECKED = 'unchecked';

    /** Stands for every value no rule names; no real fact is empty. */
    private const OTHER = '';

    /** Combinations looked at; beyond it the answer is unknown (UNCHECKED, null), never "fine". */
    private const MAX_COMBINATIONS = 20000;

    /**
     * Rules that decide nothing, or may. A rule of another service does not count: it may refuse the order.
     *
     * @param list<array{match: array<string, list<string>>, provider: string}> $rules
     * @return array<int, string> COVERED, CONTRADICTS or UNCHECKED by index of the rule
     */
    public static function unreached(array $rules): array
    {
        $out = [];

        foreach ($rules as $index => $rule) {
            $match = $rule['match'];

            if (isset($match['country'], $match['billing_country']) && !in_array([IssuerRules::ANY], [$match['country'], $match['billing_country']], true)
                && array_intersect($match['country'], $match['billing_country']) === []) {
                $out[$index] = self::CONTRADICTS;

                continue;
            }

            $earlier = array_filter(array_slice($rules, 0, $index), static fn (array $r) => $r['provider'] === $rule['provider']);

            if ($earlier === []) {
                continue;
            }

            if (array_product(array_map('count', $match)) > self::MAX_COMBINATIONS) {
                $out[$index] = self::UNCHECKED;

                continue;
            }

            foreach (self::product($match) as $values) {
                if (array_filter($earlier, static fn (array $r) => self::offers($r['match'], $values)) === []) {
                    continue 2;
                }
            }

            $out[$index] = self::COVERED;
        }

        return $out;
    }

    /**
     * The buyers no rule matches, by country of the payer, or of the delivery for orders with only a delivery address.
     *
     * @param list<array{match: array<string, list<string>>, provider: string}> $rules
     * @param bool $single one service issues, so without rules it gets every order
     * @param array{rules: list<array{match: array<string, list<string>>, provider: string}>, single: bool}|null $before only buyers these
     *        rules did match
     * @return list<array{countries: list<string>, others: bool, any: bool, partly: bool, delivery_only: bool, example: array<string, list<string>>}>|null null: too many combinations to look at; `others`: also
     *         every country no rule names; `any`: no rule names a country; `partly`: only some orders, such as `example`
     *         (an empty list there: any value no rule names); `delivery_only`: only orders without a billing country, which a rule asks for
     */
    public static function gaps(array $rules, bool $single, ?array $before = null): ?array
    {
        if ($rules === [] && $single) {
            return [];
        }

        $all = [...$rules, ...($before['rules'] ?? [])];
        $gaps = [];
        // An order with only a delivery address has a country, but a `billing_country` rule waits for the payer's.
        $asksPayer = array_filter($rules, static fn (array $r) => isset($r['match']['billing_country'])) !== [];

        foreach ($asksPayer ? [false, true] : [false] as $deliveryOnly) {
            $dimensions = self::dimensions($all, $deliveryOnly);

            if (array_product(array_map('count', $dimensions)) > self::MAX_COMBINATIONS) {
                return null;
            }

            foreach ($dimensions['country'] as $countries) {
                $open = [];
                $new = false;
                $total = 0;

                foreach (self::product(['country' => [$countries]] + $dimensions) as $classes) {
                    $facts = array_map(static fn (array $class) => $class[0], $classes);
                    $facts['billing_country'] = $facts['country'];
                    $total++;

                    if ($deliveryOnly) {
                        $facts['delivery_country'] = $facts['country'];

                        if (!self::matched($rules, $single, $facts)) {
                            continue; // already a gap for the orders with a billing country
                        }

                        $facts['billing_country'] = null;
                    }

                    if (!self::matched($rules, $single, $facts)) {
                        $open[] = $classes;
                        $new = $new || $before === null || self::matched($before['rules'], $before['single'], $facts);
                    }
                }

                if (!$new) {
                    continue;
                }

                $partly = count($open) < $total;
                $example = $partly ? array_filter($open[0], static fn (string $field) => $field !== 'country' && count($dimensions[$field]) > 1, ARRAY_FILTER_USE_KEY) : [];
                $example = array_map(static fn (array $class) => in_array(self::OTHER, $class, true) ? [] : $class, $example);
                $key = json_encode([$deliveryOnly, $partly, $example]);
                $gaps[$key] ??= ['countries' => [], 'others' => false, 'any' => count($dimensions['country']) === 1, 'partly' => $partly, 'delivery_only' => $deliveryOnly, 'example' => $example];
                $gaps[$key]['countries'] = [...$gaps[$key]['countries'], ...array_values(array_diff($countries, [self::OTHER]))];
                $gaps[$key]['others'] = $gaps[$key]['others'] || in_array(self::OTHER, $countries, true);
            }
        }

        return array_values($gaps);
    }

    /**
     * The facts whose absence makes an order wait that the rules before gave to a service. For a list gaps() could
     * check: these are fewer combinations. A missing billing country is in gaps().
     *
     * @param list<array{match: array<string, list<string>>, provider: string}> $rules
     * @param array{rules: list<array{match: array<string, list<string>>, provider: string}>, single: bool} $before
     * @return list<string> of IssuerRules::FIELDS
     */
    public static function waits(array $rules, array $before): array
    {
        // With any rule an order needs a country, without rules the only service gets it without one.
        $out = $rules !== [] && $before['rules'] === [] && $before['single'] ? ['country'] : [];
        $dimensions = self::dimensions([...$rules, ...$before['rules']], false);

        foreach (['delivery_country', 'buyer', 'domain'] as $field) {
            if (array_filter($rules, static fn (array $r) => isset($r['match'][$field])) === []) {
                continue;
            }

            foreach (self::product(array_diff_key($dimensions, [$field => true])) as $classes) {
                $facts = [$field => null] + array_map(static fn (array $class) => $class[0], $classes);
                $facts['billing_country'] = $facts['country'];

                if (self::matched($before['rules'], $before['single'], $facts) && self::stop($rules, $facts) === $field) {
                    $out[] = $field;

                    break;
                }
            }
        }

        return $out;
    }

    /** @param array<string, string|null> $facts */
    private static function matched(array $rules, bool $single, array $facts): bool
    {
        return $rules === [] ? $single : self::stop($rules, $facts) === true;
    }

    /**
     * @param array<string, string|null> $facts
     * @return bool|string true when a rule matches, or the missing fact the order waits for at the first rule that needs it
     */
    private static function stop(array $rules, array $facts): bool|string
    {
        foreach ($rules as $rule) {
            $match = IssuerRules::matches($rule['match'], $facts);

            if ($match !== false) {
                return $match;
            }
        }

        return false;
    }

    /**
     * Per fact, the values the rules tell apart: two countries every rule treats alike are one class.
     *
     * @return array<string, list<list<string>>>
     */
    private static function dimensions(array $rules, bool $deliveryOnly): array
    {
        $out = [];
        // With only a delivery address, its country is the only one.
        $countries = $deliveryOnly
            ? ['country' => ['country', 'billing_country', 'delivery_country']]
            : ['country' => ['country', 'billing_country'], 'delivery_country' => ['delivery_country']];

        foreach ($countries + ['buyer' => ['buyer'], 'currency' => ['currency'], 'domain' => ['domain']] as $fact => $fields) {
            $named = [];

            foreach ($rules as $rule) {
                foreach ($fields as $field) {
                    $named = [...$named, ...($rule['match'][$field] ?? [])];
                }
            }

            $values = $fact === 'buyer' ? [IssuerRules::BUSINESS, IssuerRules::CONSUMER] : [...array_diff(array_unique($named), [IssuerRules::ANY]), self::OTHER];
            $classes = [];

            foreach ($values as $value) {
                $signature = '';

                foreach ($rules as $rule) {
                    foreach ($fields as $field) {
                        $signature .= IssuerRules::matches(array_intersect_key($rule['match'], [$field => true]), [$field => $value]) === true ? '1' : '0';
                    }
                }

                $classes[$signature][] = $value;
            }

            $out[$fact] = array_values($classes);
        }

        return $out;
    }

    /**
     * Whether an earlier rule stops every order with these values: it matches them, or waits for a value they lack.
     *
     * @param array<string, list<string>> $match
     * @param array<string, string> $values one per condition of the later rule
     */
    private static function offers(array $match, array $values): bool
    {
        foreach ($match as $field => $allowed) {
            // With rules an order always has `country`: the payer's, or the delivery one, for which a `billing_country` rule waits.
            $value = $values[$field] ?? match ($field) {
                'country' => $values['billing_country'] ?? null,
                'billing_country' => $values['country'] ?? null,
                default => null,
            };

            if ($allowed !== [IssuerRules::ANY] && !($field === 'buyer' && count($allowed) === 2) && !in_array($value, $allowed, true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @template T
     * @param array<string, list<T>> $lists
     * @return \Generator<array<string, T>>
     */
    private static function product(array $lists): \Generator
    {
        if ($lists === []) {
            yield [];

            return;
        }

        $field = array_key_first($lists);
        $values = array_shift($lists);

        foreach ($values as $value) {
            foreach (self::product($lists) as $rest) {
                yield [$field => $value] + $rest;
            }
        }
    }
}
