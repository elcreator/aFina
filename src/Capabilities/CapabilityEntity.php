<?php

namespace Elcreator\aFina\Capabilities;

/** The accounting record or duty a capability is about. */
enum CapabilityEntity: string
{
    case INVOICE = 'invoice';
    case RECEIPT = 'receipt';
    case E_INVOICE = 'e_invoice';
    /** Tax treatments: rates, exemptions, reverse charge, several taxes of a line. */
    case TAX = 'tax';
    /** Credit notes and other corrections of an issued document. */
    case ADJUSTMENT = 'adjustment';
    case PAYMENT = 'payment';
    /** Payouts of a payment provider with their fees. */
    case SETTLEMENT = 'settlement';
    case FX = 'fx';
    /** The period a service is supplied in. */
    case SERVICE_PERIOD = 'service_period';
    case VOUCHER = 'voucher';
    case RETENTION = 'retention';
    case DEADLINE = 'deadline';
    /** Reading back what the service holds and comparing it. */
    case READ_BACK = 'read_back';
}
