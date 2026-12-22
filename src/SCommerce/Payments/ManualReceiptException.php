<?php

namespace Elcreator\aFina\SCommerce\Payments;

/** Why a receipt was not recorded; the text for the manager is `aFina::global.receipt_error_<reason>`. */
final class ManualReceiptException extends \RuntimeException
{
    public const AMOUNT = 'amount';
    public const TOO_MUCH = 'too_much';
    public const METHOD = 'method';
    public const ORDER = 'order';
    public const FORM = 'form';
    public const REPEATED = 'repeated';
    public const DATE = 'date';
    public const REFERENCE = 'reference';

    public function __construct(public readonly string $reason)
    {
        parent::__construct('The payment was not recorded: ' . $reason . '.');
    }
}
