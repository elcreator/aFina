<?php

namespace Elcreator\aFina\Finance\Data;

/** Kinds of provider facts this Finance slice records. */
enum FactKind: string
{
    /** Money captured: one journal row and one PaymentCaptured. */
    case CAPTURE = 'capture';
    /** The remote payment exists and awaits the payer; moves status only, no money. */
    case PENDING = 'pending';
}
