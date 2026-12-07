<?php

namespace Elcreator\aFina\Operations;

/**
 * What an effect or recovery callback gets: pass operationId or idempotencyKey on as the provider idempotency key.
 *
 * $createdAt is when the operation was first recorded, the same in every attempt and recovery, so a recovery can
 * look for the remote effect from then on rather than from now. Second precision; null only from a runner or row
 * that does not know it.
 *
 * $lastDispatchedAt is when the runner last handed the operation to the effect: now, in the effect; the latest attempt,
 * in a recovery. A request may still be in flight for a while after it, so a recovery that wants to conclude "never
 * received" counts that window from $lastDispatchedAt, or from $createdAt when it is null (never dispatched, or a runner
 * that does not know it). A row left unfinished by the upgrade that added the column carries the upgrade time, never
 * null, since it may have been sent long after it was recorded. Read back from the row, it may be up to a second early:
 * keep a margin.
 */
final readonly class OperationContext
{
    public function __construct(
        public string $operationId,
        public string $idempotencyKey,
        public int $attempt,
        public OperationRequest $request,
        public ?\DateTimeImmutable $createdAt = null,
        public ?\DateTimeImmutable $lastDispatchedAt = null,
    ) {
    }
}
