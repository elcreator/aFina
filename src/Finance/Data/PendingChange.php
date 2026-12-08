<?php

namespace Elcreator\aFina\Finance\Data;

use Elcreator\aFina\Events\Timestamp;
use Elcreator\aFina\Finance\FinanceException;

/** A price change the provider applies on its own at $effectiveAt, e.g. a downgrade at the period end. */
final readonly class PendingChange
{
    public function __construct(public string $priceRef, public string $effectiveAt)
    {
        if ($priceRef === '' || strlen($priceRef) > 191) {
            throw new FinanceException('A pending change names a price of 1 to 191 bytes.');
        }

        if (Timestamp::parse($effectiveAt) === null) {
            throw new FinanceException('A pending change time is RFC 3339 UTC with milliseconds.');
        }
    }

    /** @return array{price_ref: string, effective_at: string} */
    public function toArray(): array
    {
        return ['price_ref' => $this->priceRef, 'effective_at' => $this->effectiveAt];
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        return new self((string) ($data['price_ref'] ?? ''), (string) ($data['effective_at'] ?? ''));
    }
}
