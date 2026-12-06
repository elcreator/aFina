<?php

namespace Elcreator\aFina\SCommerce;

use Carbon\Carbon;
use Elcreator\aFina\Commerce\OrderLine;
use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Events\CurrencyTable;
use Elcreator\aFina\Events\Money;

/**
 * Maps a raw `s_orders` row (attributes, JSON columns encoded or decoded) to a snapshot.
 * Works on arrays so it needs no sCommerce class.
 */
final class OrderMapper
{
    public const SOURCE = 'scommerce';

    /** @param array<string, mixed> $row */
    public function snapshot(array $row, int $revision = 0): OrderSnapshot
    {
        $currency = strtoupper((string) ($row['currency'] ?? ''));
        $environment = self::environment(self::json($row['meta'] ?? null));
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
            self::scalars(self::json($row['delivery_info'] ?? null)),
            (int) ($row['status'] ?? 0),
            (int) ($row['payment_status'] ?? 0),
            self::time($row['created_at'] ?? null),
            self::time($row['updated_at'] ?? $row['created_at'] ?? null),
            $currency,
            self::money($row['cost'] ?? 0, $currency),
            $this->lines(self::json($row['products'] ?? null), $currency),
            ($row['deleted_at'] ?? null) !== null || (int) ($row['status'] ?? 1) === 0,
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
            );
        }

        return $lines;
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
