<?php

namespace Elcreator\aFina\Events;

interface EventPublisher
{
    /**
     * Durably stores the event and one delivery per subscribed consumer. Inside an
     * open transaction on the publisher's connection it joins that transaction.
     */
    public function publish(IntegrationEvent $event): PublishResult;
}
