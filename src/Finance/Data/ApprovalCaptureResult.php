<?php

namespace Elcreator\aFina\Finance\Data;

use Elcreator\aFina\Finance\FinanceException;

/** A CapturesApproval provider's answer; see that interface for what each status means. */
final readonly class ApprovalCaptureResult
{
    public const CAPTURED = 'captured';
    public const NOT_APPROVED = 'not_approved';
    public const REJECTED = 'rejected';
    public const ABSENT = 'absent';
    public const UNKNOWN = 'unknown';

    /** Kinds a capture answer may prove. */
    public const FACT_KINDS = [FactKind::CAPTURE, FactKind::PENDING, FactKind::FAILURE];

    /** @param list<ProviderFact> $facts */
    private function __construct(public string $status, public array $facts = [], public ?string $errorCode = null)
    {
        foreach ($facts as $fact) {
            if (!in_array($fact->kind, self::FACT_KINDS, true) || $fact->invoice !== null) {
                throw new FinanceException('A capture answer proves only captures, pending or failure facts of its payment.');
            }
        }

        // Without facts there is no money to journal: the payment would stay pending with nothing left to look it up.
        if ($status === self::CAPTURED && $facts === []) {
            throw new FinanceException('A captured answer lists the facts it proves; answer unknown() until the capture details are known.');
        }

        if ($errorCode !== null && !preg_match(ProviderFact::REASON, $errorCode)) {
            throw new FinanceException('A capture error is a lowercase code of at most 64 bytes.');
        }
    }

    public static function captured(ProviderFact ...$facts): self
    {
        return new self(self::CAPTURED, array_values($facts));
    }

    public static function notApproved(): self
    {
        return new self(self::NOT_APPROVED);
    }

    /** @param string $errorCode lowercase machine code, e.g. `instrument_declined`; becomes the payment's failure_code */
    public static function rejected(string $errorCode = 'capture_rejected'): self
    {
        return new self(self::REJECTED, errorCode: $errorCode);
    }

    /** Only from findApprovalCapture(): proven never captured and nothing in flight. */
    public static function absent(): self
    {
        return new self(self::ABSENT);
    }

    public static function unknown(): self
    {
        return new self(self::UNKNOWN);
    }

    /** Stored as the operation result; only a captured answer is. */
    public function toArray(): array
    {
        return ['status' => $this->status, 'facts' => array_map(static fn (ProviderFact $f) => $f->toArray(), $this->facts), 'error_code' => $this->errorCode];
    }

    /** @param array<string, mixed> $data from toArray() */
    public static function fromArray(array $data): self
    {
        return new self((string) $data['status'], array_map(static fn (array $f) => ProviderFact::fromArray($f), array_values((array) ($data['facts'] ?? []))),
            isset($data['error_code']) ? (string) $data['error_code'] : null);
    }
}
