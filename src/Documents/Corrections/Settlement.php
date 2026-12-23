<?php

namespace Elcreator\aFina\Documents\Corrections;

use Elcreator\aFina\Documents\DocumentDates;
use Elcreator\aFina\Events\CurrencyTable;
use Elcreator\aFina\Events\EventValidator;

/**
 * How part of a correction was settled. Recording one moves no money: a refund is made, and a payment received,
 * elsewhere, and is only named here. The kind and ref are its identity within the correction.
 */
final readonly class Settlement
{
    /**
     * Money returned through aFina: ref is the refund's uuid (Finance\Refunds), or the uuid and `#tag` to settle more of
     * the same refund later, such as a top-up: kind and ref are one settlement's identity.
     */
    public const REFUND = 'refund';
    /** Money returned outside aFina, such as a bank transfer or a refund in the accounting service: needs evidence. */
    public const EXTERNAL_REFUND = 'external_refund';
    /** Money the customer paid for a debit: ref is the aFina payment uuid or the payer's reference. */
    public const PAYMENT = 'payment';
    /** A credit applied to another document of the customer: ref is that document's aFina id. */
    public const OFFSET = 'offset';
    /** A credit the customer keeps for later, with no money moved now: ref is the source's id of that balance. */
    public const RETAINED = 'retained';
    /**
     * A credit applied to what the corrected document itself still had open, with no money moved: ref is that
     * document's aFina id. Never cash and never a refund.
     */
    public const APPLIED = 'applied';
    public const KINDS = [self::REFUND, self::EXTERNAL_REFUND, self::PAYMENT, self::OFFSET, self::RETAINED, self::APPLIED];

    /**
     * @param string|null $settledOn the day it was settled (Y-m-d), when known
     * @param string|null $actor who recorded it, such as `manager:7` or the package
     */
    /** The aFina refund a REFUND ref names: the ref without its `#tag`; null when the tag is not 1 to 64 of `A-Za-z0-9._:-`. */
    public static function refundId(string $ref): ?string
    {
        [$id, $tag] = explode('#', $ref, 2) + [1 => null];

        return $tag === null || preg_match('/^[A-Za-z0-9._:-]{1,64}$/D', $tag) === 1 ? $id : null;
    }

    public function __construct(
        public string $kind,
        public string $ref,
        public int $amountMinor,
        public string $currency,
        public ?string $settledOn = null,
        public ?string $evidence = null,
        public ?string $actor = null,
    ) {
        $ok = in_array($kind, self::KINDS, true) && EventValidator::boundedString($ref, 1, 191) && $amountMinor > 0
            && CurrencyTable::exponent($currency) !== null && ($settledOn === null || DocumentDates::date($settledOn))
            && ($evidence === null || EventValidator::boundedString($evidence, 1, 191)) && ($actor === null || EventValidator::boundedString($actor, 1, 64))
            && ($kind !== self::EXTERNAL_REFUND || $evidence !== null);

        if (!$ok) {
            throw new \InvalidArgumentException('A settlement is one of ' . implode(', ', self::KINDS) . ' with a ref, an amount above zero in a known currency,'
                . ' an optional Y-m-d day, and evidence for an external refund.');
        }
    }
}
