<?php

namespace Elcreator\aFina\SCommerce;

use Elcreator\aFina\Addresses\AddressCheck;
use Elcreator\aFina\Addresses\AddressRule;
use Elcreator\aFina\Addresses\Countries;
use Elcreator\aFina\Commerce\PostalAddress;
use Illuminate\Database\Eloquent\Model;

/**
 * The address rule in the sCommerce checkout, whose own address fields are optional: every order needs the payer's
 * address, one with nothing to ship too. Does nothing while the rule is off.
 */
final class CheckoutAddress
{
    /** `user_info.address` keys by field of AddressCheck. */
    public const KEYS = [AddressCheck::COUNTRY => 'country', AddressCheck::STREET => 'street', AddressCheck::CITY => 'city', AddressCheck::POSTCODE => 'zip'];

    private const QUICK = 'quick';

    public function __construct(private AddressRule $rule)
    {
    }

    /**
     * `sCommerce.CheckoutValidationRules`. Rules other listeners set for the fields stay, except those that make them optional.
     *
     * @param array{data?: mixed, rules?: mixed, context?: mixed} $payload `rules` is a reference into sCommerce
     */
    public function rules(array $payload): void
    {
        if (!is_array($payload['rules'] ?? null) || !$this->rule->enforced()) {
            return;
        }

        $data = is_array($payload['data'] ?? null) ? $payload['data'] : [];
        $quick = ($payload['context'] ?? null) === self::QUICK;
        $address = is_array($data['user']['address'] ?? null) ? $data['user']['address'] : [];

        foreach (self::KEYS as $field => $key) {
            $message = self::text($quick ? 'checkout_address_quick' : 'checkout_address_' . $field);
            $rules = $payload['rules']["user.address.{$key}"] ?? ['string', 'max:' . ($field === AddressCheck::POSTCODE ? 10 : 255)];
            $rules = array_filter(is_string($rules) ? explode('|', $rules) : (is_array($rules) ? $rules : [$rules]),
                static fn (mixed $rule) => !in_array($rule, ['sometimes', 'nullable', 'required', 'bail'], true));
            // A postal code the country does not have may stay empty.
            $payload['rules']["user.address.{$key}"] = ['bail', new CheckoutAddressRule($field, $address['country'] ?? null, $message), 'nullable', ...array_values($rules)];
        }
    }

    /**
     * `sCommerce.BeforeOrderCreate`, the last step before the order is stored, for both checkouts: refuses what got past
     * the rules, and stores the country as its code.
     *
     * @throws CheckoutAddressException
     */
    public function beforeCreate(Model $order, string $source = ''): void
    {
        if (!$this->rule->enforced()) {
            return;
        }

        $user = OrderMapper::json($order->getAttribute('user_info'));
        $address = is_array($user['address'] ?? null) ? $user['address'] : [];
        $text = static fn (string $key): ?string => is_scalar($address[$key] ?? null) ? (string) $address[$key] : null;
        $country = Countries::fromProfile($text('country'));
        $missing = AddressCheck::missing(new PostalAddress(line1: $text('street'), city: $text('city'), postcode: $text('zip') ?? $text('postcode'), country: $country));

        // Only a buyer at a checkout is refused: an order another package brings here may be paid already.
        if ($missing !== [] && ($source === '' || str_starts_with($source, 'storefront'))) {
            throw new CheckoutAddressException(str_contains($source, self::QUICK) ? self::text('checkout_address_quick')
                : implode(' ', array_map(static fn (string $field) => self::text('checkout_address_' . $field), $missing)));
        }

        if ($country !== null && $country !== $address['country']) {
            $user['address']['country'] = $country;
            $order->setAttribute('user_info', $user);
        }
    }

    private static function text(string $key): string
    {
        $text = __('aFina::global.' . $key);

        return is_string($text) ? $text : $key;
    }
}
