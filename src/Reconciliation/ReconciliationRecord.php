<?php

namespace Elcreator\aFina\Reconciliation;

use Elcreator\aFina\Delivery\Subject;

/** Where one linked entity stands, as of `revision`. */
final readonly class ReconciliationRecord
{
    /**
     * @param string|null $classification of the last reading, after what was equal was agreed on; null before the first
     * @param array<string, mixed> $comparison Comparison::toArray() of it, without values
     * @param string|null $reviewCode why a person has to look, one of Reconciliation's codes
     * @param array{id: int, action: string, actor: string, reason: ?string, at: string, inputs: array<string, string|bool>, writes: ?bool}|null $decision the one
     *        that stands on exactly what is different now; `inputs` is what the person entered, `writes` whether a write may rely on it
     * @param bool $writing an export is on its way
     * @param string|null $failure why the last reading gave nothing; everything else is then from the one before
     */
    public function __construct(
        public string $id,
        public EntityIdentity $identity,
        public ?Subject $local,
        public int $revision,
        public ?string $classification,
        public array $comparison,
        public ?string $reviewCode,
        public ?array $decision,
        public bool $writing,
        public ?int $baselineId,
        public ?string $localRevision,
        public ?string $externalRevision,
        public ?string $checkedAt,
        public ?string $recheckAt,
        public ?string $failure,
    ) {
    }
}
