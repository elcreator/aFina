<?php

namespace Elcreator\aFina\Events;

interface EventPublisher
{
    /**
     * Durably stores the event and one delivery per subscribed consumer. Inside an
     * open transaction on the publisher's connection it joins that transaction.
     *
     * @throws InvalidEventException for a payment event that breaks the payment event contract
     *         (Payments\PaymentContract) or a document event that breaks the document event contract
     *         (Documents\DocumentContract) or a subscription event that breaks the subscription event contract
     *         (Subscriptions\SubscriptionContract), naming every offending member; nothing is stored then
     */
    public function publish(IntegrationEvent $event): PublishResult;
}
