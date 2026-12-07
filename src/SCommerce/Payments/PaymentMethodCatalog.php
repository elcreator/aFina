<?php

namespace Elcreator\aFina\SCommerce\Payments;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionException;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Finance\ProviderRegistry;
use Seiger\sCommerce\Models\sPaymentMethod;

/**
 * The administrator action "add a payment method from an aFina connection": one
 * `s_payment_methods` row per connection and method code. Idempotent: a repeated call
 * returns the existing row and never changes its `active`, position, title or settings,
 * so a method the admin switched off stays off.
 */
final class PaymentMethodCatalog
{
    public function __construct(private ConnectionRepository $connections, private ProviderRegistry $providers)
    {
    }

    /**
     * @param string $connection connection id or public id
     * @param array{active?: bool, position?: int, title?: array<string, string>, description?: array<string, string>, icon?: string, css_class?: string, brand?: string} $options
     *        used only when the row is created
     * @return array{created: bool, id: int, key: string, active: bool}
     * @throws \InvalidArgumentException when the connection, provider or method code cannot back a payment method
     */
    public function add(string $connection, string $methodCode, array $options = []): array
    {
        $connection = $this->connection($connection);
        $provider = $connection->provider();

        // Test orders are paid through the provider's test connection; a test row would never take a live order.
        if ($connection->environment() !== 'live') {
            throw new \InvalidArgumentException('Add payment methods from the live connection; test orders use the test connection of the same provider.');
        }

        if (!$this->providers->has($provider)) {
            throw new \InvalidArgumentException("Payment provider {$provider} is not registered.");
        }

        $offered = $this->providers->manifest($provider)->paymentMethods;

        if (!preg_match('/^[a-z][a-z0-9_]{0,31}$/D', $methodCode) || ($offered !== [] && !in_array($methodCode, $offered, true))) {
            throw new \InvalidArgumentException("Payment provider {$provider} does not offer the method {$methodCode}.");
        }

        // Both ledger namespaces must fit, whichever environment an order is in.
        SCommerceLedger::provider($provider, 'live');
        SCommerceLedger::provider($provider, 'test');

        $identifier = CheckoutPayments::identifier($connection->publicId(), $methodCode);
        $row = sPaymentMethod::query()->where('name', CheckoutPayments::NAME)->where('identifier', $identifier)->first();
        $created = $row === null;

        if ($created) {
            $row = new sPaymentMethod();
            $row->fill([
                'name' => CheckoutPayments::NAME,
                'class' => AFinaPaymentMethod::class,
                'identifier' => $identifier,
                'active' => (bool) ($options['active'] ?? true),
                'position' => (int) ($options['position'] ?? ((int) sPaymentMethod::query()->max('position') + 1)),
                'title' => json_encode($options['title'] ?? ['en' => ucfirst(str_replace('_', ' ', $methodCode))], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                'description' => json_encode($options['description'] ?? ['en' => ''], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            ]);
            // Not mass assignable in sCommerce.
            $row->settings = json_encode(array_intersect_key($options, array_flip(AFinaPaymentMethod::STYLE_KEYS)) ?: new \stdClass(), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            $row->save();
        }

        return ['created' => $created, 'id' => (int) $row->getKey(), 'key' => CheckoutPayments::NAME . $identifier, 'active' => (bool) $row->active];
    }

    private function connection(string $reference): Connection
    {
        try {
            return $this->connections->get($reference);
        } catch (ConnectionException) {
            try {
                return $this->connections->getByPublicId($reference);
            } catch (ConnectionException) {
                throw new \InvalidArgumentException('No aFina connection has this id or public id.');
            }
        }
    }
}
