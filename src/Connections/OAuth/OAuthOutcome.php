<?php

namespace Elcreator\aFina\Connections\OAuth;

/**
 * What a step of the connect flow came to ({@see OAuthConnect}): an outcome code, the connection when known, its
 * status after a connect and, for a start, the authorize URL to send the browser to. The URL carries the state:
 * it goes to the browser only, never to a log or an agent.
 */
final readonly class OAuthOutcome
{
    public function __construct(
        public string $outcome,
        public ?string $connectionId = null,
        public ?string $status = null,
        public ?string $url = null,
        /** The package's reason for a refused grant (GrantVetoingConnectionSource), a translation key or plain text. */
        public ?string $detail = null,
    ) {
    }
}
