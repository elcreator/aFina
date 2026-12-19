<?php

namespace Elcreator\aFina\Documents\Issuers;

/**
 * Whether a service can issue the documents of an order (DocumentIssuer::accepts()). required() and mayBeRequired()
 * come before the shop's rules; the others count only for the service a rule picks.
 */
final readonly class IssuerAnswer
{
    public const YES = 'yes';
    public const NO = 'no';
    public const UNCLEAR = 'unclear';
    public const REQUIRED = 'required';
    public const MAY_BE_REQUIRED = 'may_be_required';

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

    /**
     * The law makes this service the one that has to issue for the order: it gets the order whatever the rules say.
     * Only when the local data settles it, and never for a preference of the shop. Two services that say so leave the
     * order to a person.
     *
     * @param string $reason which duty and why it holds, for the operator and the stored decision; no customer data
     */
    public static function required(string $reason): self
    {
        return new self(self::REQUIRED, self::reason($reason));
    }

    /**
     * Such a duty may hold, but the local data does not settle it: a person decides, also when the rules pick another
     * service or there is no other one. Where no duty is in question, answer unclear().
     *
     * @param string $reason which duty and what is missing; no customer data
     */
    public static function mayBeRequired(string $reason): self
    {
        return new self(self::MAY_BE_REQUIRED, self::reason($reason));
    }

    private static function reason(string $reason): string
    {
        return trim($reason) !== '' ? trim($reason) : throw new \InvalidArgumentException('An issuer answer other than yes needs a reason.');
    }
}
