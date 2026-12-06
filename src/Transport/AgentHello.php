<?php

namespace Elcreator\aFina\Transport;

use Elcreator\aFina\Operations\OperationDescriptor;

/** What the instance announces; operations come from {@see \Elcreator\aFina\Operations\OperationRegistry::advertised()}. */
final readonly class AgentHello
{
    /**
     * @param list<OperationDescriptor> $operations
     * @param list<array{local_connection_id: string, connector_type: string, status: string, environment?: string}> $connections
     * @param list<string> $capabilities
     */
    public function __construct(
        public array $operations = [],
        public array $connections = [],
        public array $capabilities = [],
    ) {
    }
}
