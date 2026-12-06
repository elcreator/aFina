<?php

namespace Elcreator\aFina\Facts;

use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Events\Timestamp;

/**
 * A verified claim that money moved, offered by a collector. Identity is
 * provider + account + environment + kind + receipt id; aliases are only
 * identifiers whose relationship to this receipt the producer has verified.
 */
final readonly class FactCandidate
{
    /**
     * @param array<string, string> $aliases alias type => value
     * @param list<array{key: string, amount_minor: int}> $allocations never exceed the receipt in total
     * @param array<string, mixed> $context immutable execution context
     */
    public function __construct(
        public string $kind,
        public string $producer,
        public string $provider,
        public string $accountKey,
        public string $environment,
        public string $receiptId,
        public Money $money,
        public string $occurredAt,
        public string $evidenceHash = '',
        public string $evidenceRef = '',
        public array $aliases = [],
        public array $allocations = [],
        public array $context = [],
    ) {
        foreach (['kind' => $kind, 'producer' => $producer, 'provider' => $provider, 'receiptId' => $receiptId] as $name => $value) {
            if ($value === '') {
                throw new FactException("Fact {$name} is required.");
            }
        }

        if (Timestamp::parse($occurredAt) === null) {
            throw new FactException('occurredAt must be an RFC 3339 UTC timestamp with milliseconds.');
        }

        if (strlen($receiptId) > 191 || strlen($accountKey) > 191) {
            throw new FactException('Fact identity is too long.');
        }

        foreach ($aliases as $type => $value) {
            if (!is_string($type) || $type === '' || !is_string($value) || $value === '' || strlen($value) > 191) {
                throw new FactException('Aliases are non-empty strings keyed by type.');
            }
        }

        $sum = 0;

        foreach ($allocations as $allocation) {
            if (($allocation['amount_minor'] ?? 0) < 0) {
                throw new FactException('Allocation amounts are not negative.');
            }

            $sum += $allocation['amount_minor'] ?? 0;
        }

        if ($sum > abs($money->amount_minor)) {
            throw new FactException('Allocations exceed the receipt.');
        }
    }
}
