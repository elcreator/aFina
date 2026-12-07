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

    /**
     * The aFina rows of `s_payment_methods` by position, with the admin switch and whether
     * checkout can use them now (CheckoutPayments::availability()). No credentials, titles or settings.
     *
     * @return list<array{id: int, method: string, provider: string, connection_id: string, position: int, active: bool, available: bool, reason: string}>
     */
    public function methods(CheckoutPayments $checkout): array
    {
        $out = [];

        foreach (sPaymentMethod::query()->where('name', CheckoutPayments::NAME)->orderBy('position')->orderBy('id')->get() as $row) {
            $identifier = (string) $row->identifier;
            $parsed = CheckoutPayments::parse($identifier);
            $availability = $checkout->availability((bool) $row->active, $identifier);
            $connection = $availability['connection'];

            if ($connection === null && $parsed !== null) {
                try {
                    $connection = $this->connections->getByPublicId($parsed[0]);
                } catch (ConnectionException) {
                    $connection = null;
                }
            }

            $out[] = [
                'id' => (int) $row->getKey(),
                'method' => $parsed[1] ?? '',
                'provider' => $connection?->provider() ?? '',
                'connection_id' => $connection?->id() ?? '',
                'position' => (int) $row->position,
                'active' => (bool) $row->active,
                'available' => $availability['available'],
                'reason' => $availability['reason'],
            ];
        }

        return $out;
    }

    /**
     * The live connections of registered payment providers that add() accepts, with the method
     * codes the provider offers (empty: not restricted) and those already in sCommerce.
     *
     * @return list<array{connection_id: string, provider: string, status: string, methods: list<string>, added: list<string>}>
     */
    public function offers(): array
    {
        $added = [];

        foreach (sPaymentMethod::query()->where('name', CheckoutPayments::NAME)->get(['identifier']) as $row) {
            $parsed = CheckoutPayments::parse((string) $row->identifier);

            if ($parsed !== null) {
                $added[$parsed[0]][] = $parsed[1];
            }
        }

        $out = [];

        foreach ($this->connections->list() as $connection) {
            if ($connection->environment() !== 'live' || !$this->providers->has($connection->provider())) {
                continue;
            }

            $out[] = [
                'connection_id' => $connection->id(),
                'provider' => $connection->provider(),
                'status' => $connection->status(),
                'methods' => array_values($this->providers->manifest($connection->provider())->paymentMethods),
                'added' => $added[$connection->publicId()] ?? [],
            ];
        }

        return $out;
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
