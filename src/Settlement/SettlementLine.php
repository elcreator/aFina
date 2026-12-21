<?php

namespace Elcreator\aFina\Settlement;

use Elcreator\aFina\Events\Money;

/** One balance of a period in one currency: what it had, what moved it and what it has. Calculated from the recorded movements. */
final readonly class SettlementLine
{
    /** Opening balance and movements make the closing balance, to the cent. */
    public const BALANCED = 'balanced';
    public const DIFFERENCE = 'difference';
    /** A balance, a movement or a part of the period is not known, so nothing is proven either way. */
    public const UNKNOWN = 'unknown';

    /**
     * @param Money|null $movements what the movements add up to; null while one of them, or a part of the period, is unknown
     * @param Money|null $difference the closing balance less the opening one and the movements; null while unknown
     * @param array<string, Money> $totals gross amounts by kind, signed
     * @param Money|null $fees all fees, inside movements and by themselves, less those given back; null while one is unknown
     * @param int $unknownFees movements whose fees are unknown
     * @param int $unknownMovements movements whose effect on the balance is unknown
     * @param array<string, array<string, string>> $findings code of SettlementReconciler => numbers, decided ones included
     */
    public function __construct(
        public string $balance,
        public string $currency,
        public string $state,
        public ?Money $opening,
        public ?Money $movements,
        public ?Money $closing,
        public ?Money $difference,
        public array $totals,
        public ?Money $fees,
        public int $unknownFees,
        public int $unknownMovements,
        public array $findings,
    ) {
    }
}
