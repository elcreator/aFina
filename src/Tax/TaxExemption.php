<?php

namespace Elcreator\aFina\Tax;

use Elcreator\aFina\Events\EventValidator;

/**
 * Why a component charges no tax, as the source gave it. `evidence` is an opaque reference to where the proof is
 * kept, such as a validation request number or a file id. Neither it nor `reason` may name the buyer or hold the
 * buyer's ids: both stay with the order and the document.
 */
final readonly class TaxExemption
{
    /**
     * @param string|null $code the source's or a code list's reason code, such as VATEX-EU-IC
     * @param string|null $reason the text printed on the document
     */
    public function __construct(public ?string $code = null, public ?string $reason = null, public ?string $evidence = null)
    {
        if ($code === null && $reason === null && $evidence === null) {
            throw new \InvalidArgumentException('An exemption gives a code, a reason or a reference to its evidence.');
        }

        foreach ([[$code, 64], [$reason, 500], [$evidence, 191]] as [$value, $max]) {
            if ($value !== null && !EventValidator::boundedString($value, 1, $max)) {
                throw new \InvalidArgumentException('An exemption has a code of 1 to 64, a reason of 1 to 500 and an evidence reference of 1 to 191 characters.');
            }
        }
    }

    /** @param array<string, mixed> $data toArray() output */
    public static function fromArray(array $data): self
    {
        return new self($data['code'] ?? null, $data['reason'] ?? null, $data['evidence'] ?? null);
    }

    /** @return array{code: ?string, reason: ?string, evidence: ?string} */
    public function toArray(): array
    {
        return ['code' => $this->code, 'reason' => $this->reason, 'evidence' => $this->evidence];
    }
}
