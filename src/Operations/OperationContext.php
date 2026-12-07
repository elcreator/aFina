<?php

namespace Elcreator\aFina\Operations;

/** What an effect or recovery callback gets: pass operationId or idempotencyKey on as the provider idempotency key. */
final readonly class OperationContext
{
    public function __construct(
        public string $operationId,
        public string $idempotencyKey,
        public int $attempt,
        public OperationRequest $request,
    ) {
    }
}
