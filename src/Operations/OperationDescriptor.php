<?php

namespace Elcreator\aFina\Operations;

/** One registry entry: an operation a connector or package can run, with its class and scope. */
final readonly class OperationDescriptor
{
    /** OperationClass case name, such as NORMAL_WRITE. */
    public string $class;

    /**
     * @param string $class an OperationClass case name or value; kept as the case name
     * @param string $connector connector id from its manifest; '' for a package operation outside any connector
     */
    public function __construct(
        public string $operation,
        string $class,
        public string $scope,
        public int $schemaVersion = 1,
        public string $connector = '',
    ) {
        if (trim($operation) === '' || trim($scope) === '') {
            throw new \InvalidArgumentException('An operation descriptor needs an operation name and a scope.');
        }

        $this->class = OperationClass::parse($class)?->name
            ?? throw new \InvalidArgumentException("Unknown operation class {$class}.");

        if ($schemaVersion < 1) {
            throw new \InvalidArgumentException('A schema version is positive.');
        }
    }

    public function operationClass(): OperationClass
    {
        return OperationClass::parse($this->class);
    }

    /** @return array{operation: string, class: string, scope: string, schema_version: int} */
    public function toArray(): array
    {
        return ['operation' => $this->operation, 'class' => $this->class, 'scope' => $this->scope, 'schema_version' => $this->schemaVersion];
    }
}
