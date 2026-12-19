<?php

namespace Elcreator\aFina\Documents\Issuers;

/** What a service already has for an order (DocumentIssuer::holds()). */
final readonly class IssuerHolding
{
    private function __construct(public bool $unfinished, public string $connectionId)
    {
        if (strlen($connectionId) > 36) {
            throw new \InvalidArgumentException('A connection id is at most 36 bytes.');
        }
    }

    /** A document that is not cancelled: an invoice, a proforma or a draft. */
    public static function document(string $connectionId = ''): self
    {
        return new self(false, $connectionId);
    }

    /** A creation that was started and may have reached the service. */
    public static function unfinished(string $connectionId = ''): self
    {
        return new self(true, $connectionId);
    }
}
