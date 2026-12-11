<?php

namespace Elcreator\aFina\Payments;

/** A refund request call refused; `$code` is one of the constants, `$refusal` the refund refusal reason for REFUSED. */
final class RefundRequestException extends \RuntimeException
{
    public const NOT_FOUND = 'not_found';
    public const CONFLICT = 'conflict';
    public const PERMISSION_DENIED = 'permission_denied';
    public const INVALID = 'invalid';
    /** The payment refunder refused before anything was reserved; the request stays `requested`. */
    public const REFUSED = 'refused';

    public function __construct(public readonly string $reason, string $message, public readonly ?string $field = null, public readonly ?string $refusal = null)
    {
        parent::__construct($message);
    }
}
