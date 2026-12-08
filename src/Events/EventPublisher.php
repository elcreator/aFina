<?php

namespace Elcreator\aFina\Events;

interface EventPublisher
{
    /**
     * Durably stores the event and one delivery per subscribed consumer. Inside an
     * open transaction on the publisher's connection it joins that transaction.
     *
     * @throws InvalidEventException for a payment event that breaks the payment event contract
     *         (Payments\PaymentContract), naming every offending member; nothing is stored then
     */
    public function publish(IntegrationEvent $event): PublishResult;
}
