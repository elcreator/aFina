<?php

namespace Elcreator\aFina\Finance\Data;

use Elcreator\aFina\Finance\FinanceException;

/** A CancelsPayment provider's answer; see that interface for what each status means. */
final readonly class PaymentCancelResult
{
    public const CANCELED = 'canceled';
    public const ALREADY_FINAL = 'already_final';
    public const UNKNOWN = 'unknown';

    private const KINDS = [
        self::CANCELED => [FactKind::CANCELED, FactKind::EXPIRED],
        self::ALREADY_FINAL => [FactKind::CAPTURE, FactKind::FAILURE, FactKind::EXPIRED, FactKind::CANCELED],
        self::UNKNOWN => [],
    ];

    /** @param list<ProviderFact> $facts */
    private function __construct(public string $status, public array $facts = [])
    {
        if (!isset(self::KINDS[$status])) {
            throw new FinanceException('Unknown cancel answer ' . $status . '.');
        }

        foreach ($facts as $fact) {
            if (!in_array($fact->kind, self::KINDS[$status], true) || $fact->invoice !== null) {
                throw new FinanceException('A cancel answer proves only the final state of its payment.');
            }
        }

        // Without facts there is nothing to record: the payment would stay pending although the provider says it is final.
        if ($status === self::ALREADY_FINAL && $facts === []) {
            throw new FinanceException('An already final answer lists the facts it proves; answer unknown() until they are known.');
        }
    }

    public static function canceled(ProviderFact ...$facts): self
    {
        return new self(self::CANCELED, array_values($facts));
    }

    public static function alreadyFinal(ProviderFact ...$facts): self
    {
        return new self(self::ALREADY_FINAL, array_values($facts));
    }

    public static function unknown(): self
    {
        return new self(self::UNKNOWN);
    }

    /** Stored as the operation result. */
    public function toArray(): array
    {
        return ['status' => $this->status, 'facts' => array_map(static fn (ProviderFact $f) => $f->toArray(), $this->facts)];
    }

    /** @param array<string, mixed> $data from toArray() */
    public static function fromArray(array $data): self
    {
        return new self((string) $data['status'], array_map(static fn (array $f) => ProviderFact::fromArray($f), array_values((array) ($data['facts'] ?? []))));
    }
}
