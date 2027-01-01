<?php

namespace Elcreator\aFina\Webhooks;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionSources;

/** The webhook address of a connection as its page shows it: of the answering connection source, else of the connector intake. */
final class WebhookEndpoints
{
    /** Names the site's public address where the CMS does not know it; see the WebhookUrls binding. */
    public const SITE_URL_SETTING = 'cms.settings.aFina.scommerce.site_url';

    public function __construct(private ConnectionSources $sources, private WebhookRegistry $registry, private WebhookUrls $urls)
    {
    }

    /**
     * Null when no webhooks arrive for the connection. `url` is null while the site's address is unknown, and
     * `missing_setting` then names the setting to fill in.
     *
     * @return array{url: ?string, missing_setting: ?string, events: list<string>}|null
     */
    public function of(Connection $connection): ?array
    {
        $endpoint = $connection->publicId() === '' ? null : $this->endpoint($connection);

        if ($endpoint === null) {
            return null;
        }

        $url = $this->urls->forRoute($endpoint->route, $connection);

        return ['url' => $url, 'missing_setting' => $url === null ? self::SITE_URL_SETTING : null, 'events' => $endpoint->events];
    }

    private function endpoint(Connection $connection): ?WebhookEndpoint
    {
        $declared = $this->sources->webhookEndpoint($connection);

        if ($declared !== null) {
            return $declared;
        }

        $verifier = $this->registry->verifier($connection->provider());

        return $verifier === null ? null : WebhookEndpoint::of(ConnectorWebhookIntake::ROUTE, $verifier, $connection);
    }
}
