<?php

namespace Elcreator\aFina\Operations;

/** @internal One claim of an operation. Only the holder of the current token can record an outcome. */
final readonly class OperationLease
{
    public function __construct(
        public string $operationId,
        public string $token,
        public int $attempts,
        public \DateTimeInterface $until,
        public ?\DateTimeImmutable $dispatchedAt = null,
    ) {
    }
}
