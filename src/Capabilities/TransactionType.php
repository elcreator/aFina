<?php

namespace Elcreator\aFina\Capabilities;

/** The business transaction a capability is about. */
enum TransactionType: string
{
    /** Not tied to one transaction type, such as retention. It does not stand for the other cases. */
    case ANY = 'any';
    case SALE = 'sale';
    /** Money received before the supply. */
    case ADVANCE = 'advance';
    /** One period of a subscription. */
    case SUBSCRIPTION = 'subscription';
    case REFUND = 'refund';
    /** A changed or wrong document where no money moves. */
    case CORRECTION = 'correction';
    case CANCELLATION = 'cancellation';
    case PAYOUT = 'payout';
}
