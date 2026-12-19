<?php

namespace Elcreator\aFina\Addresses;

use Elcreator\aFina\Commerce\NotFoundException;
use Elcreator\aFina\Commerce\OrderProviderInterface;
use Elcreator\aFina\Commerce\PostalAddress;
use Elcreator\aFina\Documents\Issuers\OrderIdentity;

/** Asks for the address of an order before a new payment of it is opened. */
final class PaymentAddresses
{
    /** @param \Closure(): ?OrderProviderInterface $orders the site's order source, null when it has none */
    public function __construct(private AddressRule $rule, private AddressRequests $requests, private \Closure $orders)
    {
    }

    /**
     * What the order lacks, and a request to a person when it lacks something. Empty while the rule is off.
     *
     * @param PostalAddress|(\Closure(): ?PostalAddress)|null $given the payer's address as the order source passed it; else the order is read. An
     *        order that neither gives is taken as one without an address
     * @return list<string> fields of AddressCheck
     */
    public function missing(OrderIdentity $order, PostalAddress|\Closure|null $given = null): array
    {
        if (!$this->rule->enforced()) {
            return [];
        }

        $given = $given instanceof \Closure ? $given() : $given;
        $missing = AddressCheck::missing($given ?? $this->stored($order));

        // A source that does not report changed orders closes its request this way.
        $missing === [] ? $this->requests->close($order, AddressRequests::DONE, AddressRequests::SELF) : $this->requests->ask($order, $missing, AddressRequests::PAYMENT);

        return $missing;
    }

    private function stored(OrderIdentity $order): ?PostalAddress
    {
        $provider = $order->localType === 'order' ? ($this->orders)() : null;

        try {
            $snapshot = $provider?->get($order->localId);
        } catch (NotFoundException) {
            return null;
        }

        // The provider may be another shop's: an id alone does not name the order.
        return $snapshot?->source === $order->source ? $snapshot->billingAddress : null;
    }
}
