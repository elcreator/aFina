<?php

namespace Elcreator\aFina\Documents\Issuers;

/** Whether a service can issue the documents of an order (DocumentIssuer::accepts()). */
final readonly class IssuerAnswer
{
    public const YES = 'yes';
    public const NO = 'no';
    public const UNCLEAR = 'unclear';

    private function __construct(public string $answer, public string $reason = '')
    {
    }

    public static function yes(): self
    {
        return new self(self::YES);
    }

    /**
     * The service never issues for such an order, such as an e-invoice network for a consumer: the next matching rule
     * is tried. Not for a service that cannot do it right now.
     *
     * @param string $reason for the operator; no customer data, no secrets
     */
    public static function no(string $reason): self
    {
        return new self(self::NO, self::reason($reason));
    }

    /** The local data does not say: a person decides, no other service is tried. */
    public static function unclear(string $reason): self
    {
        return new self(self::UNCLEAR, self::reason($reason));
    }

    private static function reason(string $reason): string
    {
        return trim($reason) !== '' ? trim($reason) : throw new \InvalidArgumentException('An issuer answer other than yes needs a reason.');
    }
}
