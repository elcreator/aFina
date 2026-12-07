<?php

namespace Elcreator\aFina\Operations;

interface OperationRunner
{
    /**
     * Runs $effect at most once per idempotency key, unless the remote proves an earlier
     * attempt had no effect. A repeated call with the same key and request returns the
     * recorded outcome; with a different request it throws OperationConflictException.
     *
     * @param callable(OperationContext): mixed $effect the remote call; its return value is stored as the result
     * @param (callable(OperationContext): Recovery)|null $recover asks the remote what became of an
     *        unknown attempt; required when the request declares RecoveryStrategy::QUERY
     */
    public function run(OperationRequest $request, callable $effect, ?callable $recover = null): OperationResult;
}
