<?php

namespace Elcreator\aFina\SCommerce;

use Carbon\Carbon;
use Elcreator\aFina\Commerce\OrderLine;
use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Commerce\OrderTotals;
use Elcreator\aFina\Events\CurrencyTable;
use Elcreator\aFina\Events\Money;

/**
 * Maps a raw `s_orders` row (attributes, JSON columns encoded or decoded) to a snapshot.
 * Works on arrays so it needs no sCommerce class.
 *
 * Tax data comes only from what sCommerce stored (`sCommerce.ResolveOrderTaxes` listeners:
 * line `tax_*` keys and `s_orders.totals`); a missing or malformed value stays null.
 */
final class OrderMapper
{
    public const SOURCE = 'scommerce';

    /**
     * Address keys lifted from a nested sCommerce delivery address (`delivery_info.address` or
     * `delivery_info.<method>`, also as `recipient_<key>`). Names, phones and carrier refs stay out.
     */
    public const ADDRESS_KEYS = ['address', 'street', 'house', 'build', 'flat', 'room', 'city', 'region', 'zip', 'postcode', 'country', 'warehouse'];

    /** @param array<string, mixed> $row */
    public function snapshot(array $row, int $revision = 0): OrderSnapshot
    {
        $currency = strtoupper((string) ($row['currency'] ?? ''));
        $environment = self::environmentOf($row);
        $user = self::json($row['user_info'] ?? null);
        $userId = (int) ($row['user_id'] ?? 0);
        $email = strtolower(trim((string) ($user['email'] ?? '')));

        return new OrderSnapshot(
            self::SOURCE,
            (string) $row['id'],
            isset($row['uuid']) && $row['uuid'] !== '' ? (string) $row['uuid'] : null,
            $revision,
            $environment,
            $userId > 0 ? (string) $userId : null,
            $userId === 0 && $email !== '' ? self::guestIdentity($email, $environment) : null,
            self::scalars($user),
            self::shipping(self::json($row['delivery_info'] ?? null)),
            (int) ($row['status'] ?? 0),
            (int) ($row['payment_status'] ?? 0),
            self::time($row['created_at'] ?? null),
            self::time($row['updated_at'] ?? $row['created_at'] ?? null),
            $currency,
            self::money($row['cost'] ?? 0, $currency),
            $this->lines(self::json($row['products'] ?? null), $currency),
            ($row['deleted_at'] ?? null) !== null || (int) ($row['status'] ?? 1) === 0,
            // The stored business number as is; never the `identifier`, which opens the pay link.
            is_scalar($row['reference'] ?? null) && trim((string) $row['reference']) !== '' ? trim((string) $row['reference']) : null,
            self::totals(self::json($row['totals'] ?? null), $currency),
        );
    }

    /** Stable per source and environment, derived from the normalized email; never a raw user id of zero. */
    public static function guestIdentity(string $normalizedEmail, string $environment): string
    {
        return 'guest_' . substr(hash('sha256', self::SOURCE . "\n" . $environment . "\n" . $normalizedEmail), 0, 32);
    }

    /** @return list<OrderLine> */
    private function lines(array $products, string $currency): array
    {
        $lines = [];
        $seen = [];

        foreach (array_values($products) as $line) {
            if (!is_array($line)) {
                continue;
            }

            $productId = (int) ($line['product_id'] ?? $line['id'] ?? 0);
            $optionId = (int) ($line['option_id'] ?? 0);
            $key = is_string($line['line_key'] ?? null) && $line['line_key'] !== '' ? $line['line_key'] : $productId . ':' . $optionId;
            // Legacy lines without a key: equal keys stay distinct by occurrence.
            $seen[$key] = ($seen[$key] ?? 0) + 1;
            $key = $seen[$key] > 1 ? $key . '#' . $seen[$key] : $key;

            $productSku = (string) ($line['product_sku'] ?? $line['sku'] ?? '');
            $lines[] = new OrderLine(
                $key,
                $productId,
                $optionId,
                (string) (($line['sku'] ?? '') !== '' ? $line['sku'] : $productSku),
                $productSku,
                (string) ($line['title'] ?? $line['name'] ?? ''),
                (string) ($line['quantity'] ?? 1),
                self::money($line['priceAsFloat'] ?? $line['price'] ?? 0, $currency),
                self::money($line['sumAsFloat'] ?? 0, $currency),
                (bool) ($line['requires_shipping'] ?? true),
                (bool) ($line['tracks_inventory'] ?? true),
                self::rate($line['tax_rate'] ?? null),
                self::code($line['tax_code'] ?? null),
                self::optionalMoney($line['tax_amount'] ?? null, $currency),
                self::flag($line['prices_include_tax'] ?? null),
                null, // sCommerce keeps no per-line discount
            );
        }

        return $lines;
    }

    private static function totals(array $totals, string $currency): ?OrderTotals
    {
        $out = new OrderTotals(
            self::optionalMoney($totals['subtotal_net'] ?? null, $currency),
            self::optionalMoney($totals['subtotal_gross'] ?? null, $currency),
            self::optionalMoney($totals['shipping_net'] ?? null, $currency),
            self::optionalMoney($totals['shipping_gross'] ?? null, $currency),
            self::rate($totals['shipping_tax_rate'] ?? null),
            self::optionalMoney($totals['discount_gross'] ?? null, $currency),
            self::optionalMoney($totals['tax_total'] ?? null, $currency),
            self::optionalMoney($totals['grand_total'] ?? null, $currency),
            self::flag($totals['prices_include_tax'] ?? null),
        );

        return array_filter($out->toArray(), static fn ($v) => $v !== null) === [] ? null : $out;
    }

    private static function optionalMoney(mixed $amount, string $currency): ?Money
    {
        return is_numeric($amount) && is_finite((float) $amount) ? self::money($amount, $currency) : null;
    }

    /** A percent as the shortest decimal string with at most 4 places, as sCommerce rounds it. */
    private static function rate(mixed $rate): ?string
    {
        if (!is_numeric($rate) || !is_finite((float) $rate)) {
            return null;
        }

        $decimal = rtrim(rtrim(number_format((float) $rate, 4, '.', ''), '0'), '.');

        return $decimal === '-0' ? '0' : $decimal;
    }

    private static function code(mixed $code): ?string
    {
        $code = is_string($code) || is_int($code) ? trim((string) $code) : '';

        return $code !== '' && mb_strlen($code) <= 32 ? $code : null;
    }

    private static function flag(mixed $value): ?bool
    {
        return is_bool($value) ? $value : (in_array($value, [0, 1, '0', '1'], true) ? (bool) $value : null);
    }

    /**
     * The environment an order's events carry (`live` or `test`).
     *
     * @param array<string, mixed> $row raw `s_orders` attributes
     */
    public static function environmentOf(array $row): string
    {
        return self::environment(self::json($row['meta'] ?? null));
    }

    /** Decimal source amounts are rounded half up to the currency's minor unit. */
    private static function money(mixed $amount, string $currency): Money
    {
        $exponent = CurrencyTable::exponent($currency) ?? 0;

        return Money::fromDecimalString(number_format(round((float) $amount, $exponent), $exponent, '.', ''), $currency);
    }

    private static function environment(array $meta): string
    {
        $context = $meta['integration'] ?? null;

        // sCommerce: no context means live; any stored value other than "live" is test.
        return is_array($context) && ($context['environment'] ?? 'live') !== 'live' ? 'test' : 'live';
    }

    private static function time(mixed $value): string
    {
        $time = $value instanceof \DateTimeInterface ? Carbon::instance(\DateTime::createFromInterface($value)) : Carbon::parse((string) ($value ?? 'now'));

        return $time->utc()->format('Y-m-d\TH:i:s.v\Z');
    }

    /** @return array<mixed> */
    public static function json(mixed $value): array
    {
        if (is_string($value)) {
            $value = json_decode($value, true);
        }

        return is_array($value) ? $value : [];
    }

    /**
     * The flat delivery fields, plus the address fields sCommerce nests under `address` or under the
     * method's own key. A flat field always wins; a lifted street with a house number and no flat
     * `address` also gives `address`, the street line consumers print.
     *
     * @return array<string, string|int|bool|null>
     */
    private static function shipping(array $delivery): array
    {
        $out = self::scalars($delivery);
        $method = is_string($delivery['method'] ?? null) ? $delivery['method'] : '';
        $lifted = [];

        foreach ([$delivery['address'] ?? null, $method !== '' ? ($delivery[$method] ?? null) : null] as $nested) {
            if (!is_array($nested)) {
                continue;
            }

            foreach (self::ADDRESS_KEYS as $key) {
                foreach ([$key, 'recipient_' . $key] as $source) {
                    $value = $nested[$source] ?? null;

                    if (($out[$key] ?? null) === null && (is_string($value) || is_int($value)) && trim((string) $value) !== '') {
                        $out[$key] = is_string($value) ? trim($value) : $value;
                        $lifted[$key] = true;
                    }
                }
            }
        }

        if (($out['address'] ?? null) === null && isset($lifted['street'])) {
            $out['address'] = trim($out['street'] . ' ' . ($out['house'] ?? $out['build'] ?? ''));
        }

        return $out;
    }

    /** @return array<string, string|int|bool|null> */
    private static function scalars(array $data): array
    {
        $out = [];

        foreach ($data as $key => $value) {
            if (is_string($key) && (is_scalar($value) || $value === null)) {
                $out[$key] = is_float($value) ? (string) $value : $value;
            }
        }

        return $out;
    }
}
