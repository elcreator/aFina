<?php

namespace Elcreator\aFina\Connections;

/** A status transition refused because the connection is not in one of the expected statuses; nothing changed. */
final class StatusTransitionException extends ConnectionException
{
    /** @param list<string> $expected */
    public function __construct(
        public readonly string $connectionId,
        public readonly string $current,
        public readonly string $to,
        public readonly array $expected,
    ) {
        parent::__construct(sprintf(
            'Connection %s is %s, not %s: it was not moved to %s.',
            $connectionId,
            $current,
            implode(' or ', $expected),
            $to,
        ));
    }
}
