<?php

namespace Elcreator\aFina\Operations;

/**
 * Runs one registered operation on an operator's request, today only through the MCP tool
 * `afina.operation.run` (an AI agent acting for a manager). Registered in OperationHandlers by
 * the package that owns the operation; an operation without a handler can be listed but not run
 * this way.
 *
 * The handler goes through the OperationRunner with an idempotency key of its own and checks
 * its arguments itself. Callers have already checked the manager's permission for the class.
 */
interface OperationHandlerInterface
{
    /**
     * @param array<string, mixed> $arguments operator input, unvalidated
     * @return array<string, mixed> a short result for the operator: ids, states, amounts; never secrets or personal data
     * @throws \InvalidArgumentException when the arguments do not fit the operation
     */
    public function handle(OperationDescriptor $descriptor, array $arguments, LocalAuthorization $authorization): array;
}
