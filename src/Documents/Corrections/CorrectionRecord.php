<?php

namespace Elcreator\aFina\Documents\Corrections;

/**
 * A correction as aFina holds it. Its status (`pending` while reserved and not issued yet, `issued`, `abandoned`, or
 * `withdrawn` once taken back after the issuer voided its correcting document) is its own, apart from the correcting
 * document's statuses and from how it was settled.
 */
final readonly class CorrectionRecord
{
    public const PENDING = 'pending';
    public const ISSUED = 'issued';
    public const ABANDONED = 'abandoned';
    /** Issued, then taken back because the issuer voided its correcting document: no longer counted, nothing deleted. */
    public const WITHDRAWN = 'withdrawn';

    public const CREDIT = 'credit';
    public const DEBIT = 'debit';
    public const RECLASSIFICATION = 'reclassification';

    /**
     * @param list<CorrectionLine> $lines
     * @param list<SettlementRecord> $settlements
     * @param string|null $reissuedAs the correction an abandoned reservation was reissued as (CorrectionLedger::reissue())
     * @param string|null $replacedBy the correction reserved in place of a withdrawn one (CorrectionLedger::withdrawAndReserve())
     */
    public function __construct(
        public string $id,
        public string $originalId,
        public ?string $documentId,
        public string $source,
        public string $key,
        public string $relation,
        public string $direction,
        public string $currency,
        public int $netMinor,
        public string $status,
        public string $route,
        public ?string $blockedCode,
        public ?string $issuedOn,
        public ?string $evidence,
        public ?string $actor,
        public ?string $reasonCode,
        public string $statusAt,
        public array $lines,
        public array $settlements,
        public ?string $withdrawnReason = null,
        public ?string $withdrawnBy = null,
        public ?string $documentExternalId = null,
        public ?string $reissuedAs = null,
        public ?string $replacedBy = null,
    ) {
    }

    /** Whether it records the original's own cancellation by the issuer (Correction::inPlace()). */
    public function inPlace(): bool
    {
        return $this->documentId === $this->originalId;
    }

    /** What settlements that did not fail cover, in minor units. */
    public function settledMinor(): int
    {
        return array_sum(array_map(static fn (SettlementRecord $s) => $s->status === SettlementRecord::VOID ? 0 : $s->amountMinor, $this->settlements));
    }

    /** What is still to settle: money or credit owed to the customer for a credit, by the customer for a debit. */
    public function outstandingMinor(): int
    {
        return $this->status === self::ISSUED ? max(0, abs($this->netMinor) - $this->settledMinor()) : 0;
    }

    /** The ref, or `ref#n` for the next part when the correction holds that one already. */
    public function freeRef(string $kind, string $ref): string
    {
        $held = array_map(static fn (SettlementRecord $s) => $s->kind === $kind ? $s->ref : null, $this->settlements);

        for ($free = $ref, $n = 2; in_array($free, $held, true); $n++) {
            $free = $ref . '#' . $n;
        }

        return $free;
    }

    /** Whether it holds a settlement of that kind and ref. */
    public function names(string $kind, string $ref): bool
    {
        return array_filter($this->settlements, static fn (SettlementRecord $s) => $s->kind === $kind && $s->ref === $ref) !== [];
    }

    public static function directionOf(int $netMinor): string
    {
        return $netMinor < 0 ? self::CREDIT : ($netMinor > 0 ? self::DEBIT : self::RECLASSIFICATION);
    }
}
