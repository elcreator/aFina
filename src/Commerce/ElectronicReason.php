<?php

namespace Elcreator\aFina\Commerce;

/** Why an order line is delivered electronically. A closed list: integrations and translations rely on it. */
final class ElectronicReason
{
    /** A gift card whose code is sent by e-mail. */
    public const GIFT_CARD = 'gift_card';

    /** Access for a paid period. */
    public const SUBSCRIPTION = 'subscription';

    /** Any other digital line; aFina's own answer when no package declared one. */
    public const DIGITAL = 'digital';

    public const ALL = [self::GIFT_CARD, self::SUBSCRIPTION, self::DIGITAL];

    /** The value when it is a known reason, else null. */
    public static function of(mixed $reason): ?string
    {
        return in_array($reason, self::ALL, true) ? $reason : null;
    }
}
