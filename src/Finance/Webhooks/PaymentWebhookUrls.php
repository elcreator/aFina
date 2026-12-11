<?php

namespace Elcreator\aFina\Finance\Webhooks;

use Elcreator\aFina\Connections\ConnectionInterface;
use Elcreator\aFina\Webhooks\WebhookUrls;

/** The absolute URL a payment provider sends its notifications to, `afina/finance/webhooks/{publicId}`. */
final class PaymentWebhookUrls
{
    public function __construct(private WebhookUrls $urls)
    {
    }

    /** Null when the connection has no public id or the site URL is unknown (see WebhookUrls). */
    public function for(ConnectionInterface $connection): ?string
    {
        return $this->urls->forRoute(WebhookReceiver::ROUTE, $connection);
    }
}
