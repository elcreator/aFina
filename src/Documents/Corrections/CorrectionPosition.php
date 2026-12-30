<?php

namespace Elcreator\aFina\Documents\Corrections;

/**
 * Where an issued document stands after its corrections. A null amount is unknown, never zero: the original or a
 * correcting document did not tell enough. Remaining amounts are in the original's currency.
 */
final readonly class CorrectionPosition
{
    /**
     * @param int|null $originalMinor the original's tax base and VAT together
     * @param int|null $remainingMinor what is left to correct
     * @param array<string, array{rate: string, category: ?string, base_minor: int, vat_minor: int}>|null $remaining per tax treatment; null when unknown
     * @param array<string, array{line_key: string, rate: string, category: ?string, base_minor: int, vat_minor: int}> $lines per line whose original amounts are known
     * @param list<CorrectionRecord> $corrections oldest first
     * @param list<string> $documents correcting documents recorded without a correction here
     * @param list<CorrectionDuty> $duties
     * @param list<MirroredRefund> $mirrored refunds no correction is due for: notes, nothing to do
     */
    public function __construct(
        public string $originalId,
        public ?string $currency,
        public ?int $originalMinor,
        public ?int $remainingMinor,
        public ?array $remaining,
        public array $lines,
        public bool $closed,
        public array $corrections,
        public array $documents,
        public array $duties,
        public array $mirrored = [],
    ) {
    }

    /** @return list<CorrectionDuty> */
    public function duties(string $kind): array
    {
        return array_values(array_filter($this->duties, static fn (CorrectionDuty $d) => $d->kind === $kind));
    }
}
