<?php

namespace Elcreator\aFina\Operations;

/** The recorded state of an operation as one run() call left it. */
final readonly class OperationResult
{
    /**
     * @param mixed $result what the effect returned or recovery found, decoded from JSON
     * @param bool $executed this call invoked the effect
     * @param bool $recovered the result came from a recovery callback, not from the effect
     * @param bool $fenced this call lost its lease before it could record an outcome; the state is someone else's
     */
    public function __construct(
        public string $operationId,
        public string $idempotencyKey,
        public OperationState $state,
        public mixed $result,
        public int $attempts,
        public ?string $error,
        public bool $executed = false,
        public bool $recovered = false,
        public bool $fenced = false,
    ) {
    }

    public function succeeded(): bool
    {
        return $this->state === OperationState::SUCCEEDED;
    }

    /** The outcome is unknown: only a recovery callback or an operator may move it on, never a blind retry. */
    public function needsRecovery(): bool
    {
        return $this->state === OperationState::UNKNOWN;
    }

    /** Not settled yet, and calling run() again later may execute it: pending, or running under someone's lease. */
    public function retryable(): bool
    {
        return $this->state === OperationState::PENDING || $this->state === OperationState::RUNNING;
    }
}
