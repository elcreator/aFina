<?php

namespace Elcreator\aFina\SCommerce;

use Carbon\Carbon;
use Elcreator\aFina\Addresses\Countries;
use Elcreator\aFina\Commerce\ElectronicReason;
use Elcreator\aFina\Commerce\OrderCustomer;
use Elcreator\aFina\Commerce\OrderLine;
use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Commerce\OrderTotals;
use Elcreator\aFina\Commerce\PaymentInstallment;
use Elcreator\aFina\Commerce\PaymentMethod;
use Elcreator\aFina\Commerce\PostalAddress;
use Elcreator\aFina\Commerce\ShippingMethod;
use Elcreator\aFina\Events\CurrencyTable;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\SCommerce\Payments\CheckoutPayments;
use Elcreator\aFina\ServicePeriods\ServicePeriod;
use Elcreator\aFina\Tax\TaxComponent;
use Elcreator\aFina\Tax\TaxMath;

/**
 * Maps a raw `s_orders` row (attributes, JSON columns encoded or decoded) to a snapshot.
 * Works on arrays so it needs no sCommerce class.
 *
 * Tax data comes only from what sCommerce stored (`sCommerce.ResolveOrderTaxes` listeners:
 * line `tax_*` keys and `s_orders.totals`); a missing or malformed value stays null.
 * `tax_components` are read in their own shape (TaxComponent::toArray()), never made up from the single rate; one that
 * cannot be read stays as an unknown tax. `service_periods` of a line are read the same way (ServicePeriod::toArray()),
 * never made up from other keys of the line or from a date of the order.
 * The customer comes from `user_info`; `company`, `vat_validated` and the company ids only when a site's checkout
 * added them, under the names of `commerce.customer_fields` (the first non-empty one wins).
 * The payment method is `payment_info.method`, its kind from `commerce.payment_kinds` over PAYMENT_KINDS.
 */
final class OrderMapper
{
    public const SOURCE = 'scommerce';

    /**
     * Address keys lifted from a nested sCommerce delivery address (`delivery_info.address` or
     * `delivery_info.<method>`, also as `recipient_<key>`). Names, phones and carrier refs stay out.
     */
    public const ADDRESS_KEYS = ['address', 'street', 'house', 'build', 'flat', 'room', 'city', 'region', 'zip', 'postcode', 'country', 'warehouse'];

    /**
     * Dot paths of `s_orders.meta` a snapshot carries. Never `integration.testRecipients` (emails), `actorId`
     * or `reference`, nor the keys sCommerce rewrites on its own (`inventory`, `actual_quantity_ops`).
     */
    public const META_KEYS = ['integration.source'];

    /**
     * `user_info` keys of the customer's ids, tried in order; `vat` is the core checkout field. A site's
     * `commerce.customer_fields` replaces the list of each id it names.
     */
    public const CUSTOMER_FIELDS = [
        'company_id' => ['company_id', 'ico', 'company_code', 'registration_number'],
        'tax_id' => ['tax_id', 'dic'],
        'vat_id' => ['vat', 'vat_id', 'ic_dph', 'vat_number'],
    ];

    /**
     * Kinds of known payment method codes: the sCommerce core methods by their checkout key, and the method codes
     * of aFina rows (`afina_<connection public id>_<method code>`). A site's `commerce.payment_kinds` adds codes
     * and replaces kinds; an unknown code has no kind.
     */
    public const PAYMENT_KINDS = [
        'bank_invoice' => PaymentMethod::BANK_TRANSFER,
        'cash' => PaymentMethod::CASH,
        'card' => PaymentMethod::CARD,
        'bank_transfer' => PaymentMethod::BANK_TRANSFER,
        'paypal' => PaymentMethod::WALLET,
        'apple_pay' => PaymentMethod::WALLET,
        'google_pay' => PaymentMethod::WALLET,
    ];

    /** @var array<string, list<string>> */
    private array $customerFields;

    /** @var array<string, ?string> */
    private array $paymentKinds;

    /**
     * @param array<string, mixed> $customerFields id => `user_info` keys, as `commerce.customer_fields` holds them
     * @param array<string, mixed> $paymentKinds code => kind, as `commerce.payment_kinds` holds them
     * @param (\Closure(string): ?string)|null $providerOf the aFina provider of a connection by its public id
     * @param ElectronicDelivery|null $electronic tells the electronic lines an order does not mark itself; without it only stored marks count
     */
    public function __construct(array $customerFields = [], array $paymentKinds = [], private ?\Closure $providerOf = null, private ?ElectronicDelivery $electronic = null)
    {
        $kinds = self::PAYMENT_KINDS;

        foreach ($paymentKinds as $code => $kind) {
            if (is_string($code) && $code !== '') {
                // A kind outside the closed list is no kind, not the default.
                $kinds[$code] = in_array($kind, PaymentMethod::KINDS, true) ? $kind : null;
            }
        }

        $this->paymentKinds = $kinds;

        $fields = self::CUSTOMER_FIELDS;

        foreach ($customerFields as $id => $keys) {
            $keys = array_values(array_filter(is_array($keys) ? $keys : [$keys], static fn ($key) => is_string($key) && $key !== ''));

            if (isset($fields[$id]) && $keys !== []) {
                $fields[$id] = $keys;
            }
        }

        $this->customerFields = $fields;
    }

    /**
     * @param array<string, mixed> $settings the aFina settings (`cms.settings.aFina`)
     * @param (\Closure(string): ?string)|null $providerOf the aFina provider of a connection by its public id
     */
    public static function fromSettings(array $settings, ?\Closure $providerOf = null, ?ElectronicDelivery $electronic = null): self
    {
        $commerce = is_array($settings['commerce'] ?? null) ? $settings['commerce'] : [];

        return new self(
            is_array($commerce['customer_fields'] ?? null) ? $commerce['customer_fields'] : [],
            is_array($commerce['payment_kinds'] ?? null) ? $commerce['payment_kinds'] : [],
            $providerOf,
            $electronic,
        );
    }

    /**
     * Snapshots of a page of rows, with their product modes read in one query.
     *
     * @param list<array<string, mixed>> $rows
     * @return list<OrderSnapshot>
     */
    public function snapshots(array $rows): array
    {
        $ids = [];

        foreach ($this->electronic === null ? [] : $rows as $row) {
            foreach (self::json($row['products'] ?? null) as $line) {
                if (is_array($line) && !($line['requires_shipping'] ?? true) && ($id = (int) ($line['product_id'] ?? $line['id'] ?? 0)) > 0) {
                    $ids[$id] = $id;
                }
            }
        }

        $this->electronic?->preload(array_values($ids));

        try {
            return array_map(fn (array $row) => $this->snapshot($row), $rows);
        } finally {
            $this->electronic?->preload([]);
        }
    }

    /** @param array<string, mixed> $row */
    public function snapshot(array $row, int $revision = 0): OrderSnapshot
    {
        $currency = strtoupper((string) ($row['currency'] ?? ''));
        $environment = self::environmentOf($row);
        $user = self::json($row['user_info'] ?? null);
        $userId = (int) ($row['user_id'] ?? 0);
        $email = strtolower(trim((string) ($user['email'] ?? '')));
        $delivery = self::json($row['delivery_info'] ?? null);
        $lines = self::lines(self::json($row['products'] ?? null), $currency);
        $lines = array_values($this->electronic === null ? $lines : $this->electronic->resolve($lines));
        [$required, $method] = $this->delivery($delivery, $lines, self::text($row['lang'] ?? null));
        $shipping = self::shipping($delivery);

        // sCommerce's "repeat order" copies the method but not `required`; consumers read it here.
        if ($method?->code === ShippingMethod::ELECTRONIC && !$method->derived && $required === false) {
            $shipping['required'] ??= false;
        }

        // delivery() dropped aFina's mark because a line is shipped now: the flat fields must not contradict it.
        if ($method === null && self::text($delivery['method'] ?? null) !== null) {
            $shipping = ['required' => true] + array_diff_key($shipping, ['method' => 0, 'title' => 0, 'method_name' => 0]);
        }

        $customer = $this->customer($user);
        $payment = self::json($row['payment_info'] ?? null);

        return new OrderSnapshot(
            self::SOURCE,
            (string) $row['id'],
            isset($row['uuid']) && $row['uuid'] !== '' ? (string) $row['uuid'] : null,
            $revision,
            $environment,
            $userId > 0 ? (string) $userId : null,
            $userId === 0 && $email !== '' ? self::guestIdentity($email, $environment) : null,
            self::scalars($user),
            $shipping,
            (int) ($row['status'] ?? 0),
            (int) ($row['payment_status'] ?? 0),
            self::time($row['created_at'] ?? null),
            self::time($row['updated_at'] ?? $row['created_at'] ?? null),
            $currency,
            self::money($row['cost'] ?? 0, $currency),
            $lines,
            ($row['deleted_at'] ?? null) !== null || (int) ($row['status'] ?? 1) === 0,
            // The stored business number as is; never the `identifier`, which opens the pay link.
            is_scalar($row['reference'] ?? null) && trim((string) $row['reference']) !== '' ? trim((string) $row['reference']) : null,
            self::totals(self::json($row['totals'] ?? null), $currency),
            $customer,
            self::billingAddress($user, $customer),
            $required,
            self::paymentSchedule($payment, $currency),
            self::meta(self::json($row['meta'] ?? null)),
            self::text($row['lang'] ?? null),
            self::text($row['domain'] ?? null),
            $this->paymentMethod($payment),
            $method,
            !in_array($row['created_at'] ?? null, [null, ''], true),
        );
    }

    /** Stable per source and environment, derived from the normalized email; never a raw user id of zero. */
    public static function guestIdentity(string $normalizedEmail, string $environment): string
    {
        return 'guest_' . substr(hash('sha256', self::SOURCE . "\n" . $environment . "\n" . $normalizedEmail), 0, 32);
    }

    /**
     * Lines of `s_orders.products` or of sCommerce's cart, under their keys there.
     *
     * @param array<mixed> $products
     * @return array<array-key, OrderLine>
     */
    public static function lines(array $products, string $currency): array
    {
        $lines = [];
        $seen = [];

        foreach ($products as $index => $line) {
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
            $sku = (string) (($line['sku'] ?? '') !== '' ? $line['sku'] : $productSku);
            $ships = (bool) ($line['requires_shipping'] ?? true);
            $lines[$index] = new OrderLine(
                $key,
                $productId,
                $optionId,
                $sku,
                $productSku,
                (string) ($line['title'] ?? $line['name'] ?? ''),
                (string) ($line['quantity'] ?? 1),
                self::money($line['priceAsFloat'] ?? $line['price'] ?? 0, $currency),
                self::money($line['sumAsFloat'] ?? 0, $currency),
                $ships,
                (bool) ($line['tracks_inventory'] ?? true),
                self::rate($line['tax_rate'] ?? null),
                self::code($line['tax_code'] ?? null),
                self::optionalMoney($line['tax_amount'] ?? null, $currency),
                self::flag($line['prices_include_tax'] ?? null),
                null, // sCommerce keeps no per-line discount
                $productSku !== '' && $sku !== $productSku ? $sku : null,
                self::optionalMoney($line['unit_price_net'] ?? null, $currency),
                self::optionalMoney($line['unit_price_gross'] ?? null, $currency),
                null, // sCommerce stores unit prices net and gross, not line amounts
                null,
                self::gtin($line['gtin'] ?? null) ?? self::gtin($line['ean'] ?? null),
                $ships ? null : ElectronicReason::of($line[ElectronicDelivery::LINE_KEY] ?? null),
                taxComponents: TaxComponent::read($line['tax_components'] ?? null, $currency),
                servicePeriods: ServicePeriod::read($line['service_periods'] ?? null, $currency),
            );
        }

        return $lines;
    }

    /** @param array<mixed> $user */
    private function customer(array $user): ?OrderCustomer
    {
        $parts = array_filter([self::text($user['first_name'] ?? null), self::text($user['middle_name'] ?? null), self::text($user['last_name'] ?? null)], static fn (?string $part) => $part !== null);
        $name = $parts === [] ? self::text($user['name'] ?? null) : implode(' ', $parts);
        $company = self::text($user['company'] ?? null);
        $companyId = OrderCustomer::identifier($this->field($user, 'company_id'));
        $taxId = OrderCustomer::identifier($this->field($user, 'tax_id'));
        $vatId = OrderCustomer::vatIdentifier($this->field($user, 'vat_id'));
        $email = self::text($user['email'] ?? null);
        $phone = self::text($user['phone'] ?? null);

        if ($name === null && $company === null && $companyId === null && $taxId === null && $vatId === null && $email === null && $phone === null) {
            return null;
        }

        return new OrderCustomer(
            $company !== null || $companyId !== null || $vatId !== null ? OrderCustomer::COMPANY : OrderCustomer::PERSON,
            $name,
            $company,
            $vatId,
            // Only a stored boolean: a string such as "yes" is no evidence.
            is_bool($user['vat_validated'] ?? null) ? $user['vat_validated'] : null,
            $email === null ? null : strtolower($email),
            $phone,
            $companyId,
            $taxId,
        );
    }

    /** The first non-empty `user_info` value among the keys configured for this id. */
    private function field(array $user, string $id): ?string
    {
        foreach ($this->customerFields[$id] as $key) {
            if (($value = self::text($user[$key] ?? null)) !== null) {
                return $value;
            }
        }

        return null;
    }

    /** `user_info.address` as sCommerce checkout stores it: country, state, city, street, zip. */
    private static function billingAddress(array $user, ?OrderCustomer $customer): ?PostalAddress
    {
        $address = is_array($user['address'] ?? null) ? $user['address'] : [];
        $line1 = self::text($address['street'] ?? null);
        $city = self::text($address['city'] ?? null);
        $postcode = self::text($address['zip'] ?? $address['postcode'] ?? null);
        $region = self::text($address['state'] ?? $address['region'] ?? null);
        $countryText = self::text($address['country'] ?? null);

        if ($line1 === null && $city === null && $postcode === null && $region === null && $countryText === null) {
            return null;
        }

        $stored = PostalAddress::codeIn($countryText);
        $country = Countries::fromProfile($countryText) ?? $stored;

        return new PostalAddress($customer?->name, $customer?->company, $line1, null, $city, $postcode, $region, $country, $countryText, $country !== $stored);
    }

    /**
     * Whether anything is shipped, and the delivery method. An order that stores no method and ships nothing gets the
     * derived `electronic` when a line is electronic.
     *
     * @param list<OrderLine> $lines
     * @return array{?bool, ?ShippingMethod}
     */
    private function delivery(array $delivery, array $lines, ?string $lang): array
    {
        $required = self::deliveryRequired($delivery, $lines);
        $method = self::shippingMethod($delivery);

        if ($method === null) {
            return [$required, $required === false ? $this->electronic?->derivedMethod($lines, $lang) : null];
        }

        if ($method->code !== ShippingMethod::ELECTRONIC || $lines === [] || !self::isMarked($delivery, $lines)) {
            return [$required, $method];
        }

        if (array_filter($lines, static fn (OrderLine $line) => $line->requiresShipping) === []) {
            return [self::flag($delivery['required'] ?? null) ?? false, $method];
        }

        return [true, null]; // The order got a shipped line after aFina marked it.
    }

    /**
     * Whether a method `electronic` is the one ElectronicDelivery::applyTo() stores, not a method of the shop's own
     * that happens to have this code: a line holds its reason, or `delivery_info` is as written there. sCommerce
     * itself never stores `required` next to a method.
     *
     * @param list<OrderLine> $lines
     */
    private static function isMarked(array $delivery, array $lines): bool
    {
        return (self::flag($delivery['required'] ?? null) === false && self::text($delivery['title'] ?? null) !== null)
            || array_filter($lines, static fn (OrderLine $line) => $line->electronicReason !== null && !$line->reasonDerived) !== [];
    }

    /**
     * sCommerce stores `delivery_info.required = false` for a cart without shipped lines; older orders tell
     * by a chosen delivery method, then by their lines (a line without the flag is shipped).
     *
     * @param list<OrderLine> $lines
     */
    private static function deliveryRequired(array $delivery, array $lines): ?bool
    {
        $required = self::flag($delivery['required'] ?? null);

        if ($required !== null) {
            return $required;
        }

        if (self::text($delivery['method'] ?? null) !== null) {
            return true;
        }

        return $lines === [] ? null : array_filter($lines, static fn (OrderLine $line) => $line->requiresShipping) !== [];
    }

    /**
     * `payment_info.method`, the checkout key (method name and row identifier) sCommerce stores, as is. The rest of
     * `payment_info` (gateway replies merged at checkout) stays out. sCommerce keeps no title on the order, so
     * there is no label: a title read from `s_payment_methods` would change old orders when an admin renames it.
     */
    private function paymentMethod(array $payment): ?PaymentMethod
    {
        $code = self::text($payment['method'] ?? null);

        if ($code === null) {
            return null;
        }

        $afina = str_starts_with($code, CheckoutPayments::NAME) ? CheckoutPayments::parse(substr($code, strlen(CheckoutPayments::NAME))) : null;
        $kind = null;

        foreach ([$code, $afina[1] ?? null] as $key) {
            if ($key !== null && array_key_exists($key, $this->paymentKinds)) {
                $kind = $this->paymentKinds[$key];

                break;
            }
        }

        return new PaymentMethod($code, $kind, $afina !== null && $this->providerOf !== null ? ($this->providerOf)($afina[0]) : null);
    }

    /**
     * `payment_info.schedule` (sCommerce `payment-schedule`).
     *
     * @return list<PaymentInstallment>|null
     */
    private static function paymentSchedule(array $payment, string $currency): ?array
    {
        $schedule = is_array($payment['schedule'] ?? null) && array_is_list($payment['schedule']) ? $payment['schedule'] : [];
        $items = [];

        foreach ($schedule as $index => $item) {
            $kind = is_array($item) ? self::text($item['kind'] ?? null) : null;
            $amount = is_array($item) ? self::optionalMoney($item['amount'] ?? null, $currency) : null;

            if ($kind === null || $amount === null) {
                continue;
            }

            $items[] = new PaymentInstallment(self::text($item['id'] ?? null) ?? (string) ($index + 1), $kind, $amount,
                self::text($item['due'] ?? null) ?? 'checkout', self::text($item['label'] ?? null));
        }

        return $items === [] ? null : $items;
    }

    /** @return array<string, mixed>|null the META_KEYS paths that hold a scalar, nested as stored */
    private static function meta(array $meta): ?array
    {
        $out = [];

        foreach (self::META_KEYS as $path) {
            $value = $meta;

            foreach (explode('.', $path) as $segment) {
                $value = is_array($value) ? ($value[$segment] ?? null) : null;
            }

            if (is_string($value) || is_int($value) || is_bool($value)) {
                $node = &$out;

                foreach (explode('.', $path) as $segment) {
                    $node = &$node[$segment];
                }

                $node = $value;
                unset($node);
            }
        }

        return $out === [] ? null : $out;
    }

    /** A trimmed non-empty string or integer as a string; anything else is null. */
    private static function text(mixed $value): ?string
    {
        $value = is_string($value) || is_int($value) ? trim((string) $value) : '';

        return $value === '' ? null : $value;
    }

    /** Digits only (EAN-8, UPC-A, EAN-13, GTIN-14); anything else is not a GTIN. */
    private static function gtin(mixed $value): ?string
    {
        $value = is_scalar($value) ? preg_replace('/[\s-]+/', '', (string) $value) : '';

        return preg_match('/^(\d{8}|\d{12,14})$/', (string) $value) === 1 ? $value : null;
    }

    /** `delivery_info.method` is the code; the name and tax code only when the order stored them. */
    private static function shippingMethod(array $delivery): ?ShippingMethod
    {
        $code = self::text($delivery['method'] ?? null);

        if ($code === null) {
            return null;
        }

        return new ShippingMethod($code, self::text($delivery['method_name'] ?? $delivery['title'] ?? null), self::code($delivery['tax_code'] ?? null));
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
            self::optionalMoney($totals['discount_net'] ?? null, $currency),
            TaxComponent::read($totals['tax_components'] ?? null, $currency),
            TaxComponent::read($totals['shipping_tax_components'] ?? null, $currency),
            self::optionalMoney($totals['withheld_total'] ?? null, $currency),
            self::optionalMoney($totals['payable_total'] ?? null, $currency),
            in_array($totals['tax_rounding'] ?? null, TaxMath::LEVELS, true) ? $totals['tax_rounding'] : null,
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
