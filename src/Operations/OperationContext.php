<?php

namespace Elcreator\aFina\Operations;

/**
 * What an effect or recovery callback gets: pass operationId or idempotencyKey on as the provider idempotency key.
 *
 * $createdAt is when the operation was first recorded, the same in every attempt and recovery, so a recovery can
 * look for the remote effect from then on rather than from now. Second precision; null only from a runner or row
 * that does not know it.
 */
final readonly class OperationContext
{
    public function __construct(
        public string $operationId,
        public string $idempotencyKey,
        public int $attempt,
        public OperationRequest $request,
        public ?\DateTimeImmutable $createdAt = null,
    ) {
    }
}
