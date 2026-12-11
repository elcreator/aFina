<?php

namespace Elcreator\aFina\Operations;

/** One registry entry: an operation a connector or package can run, with its class and scope. */
final readonly class OperationDescriptor
{
    /** What money a FINANCIAL_WRITE operation moves; it decides which permission lets an agent start it. */
    public const MONEY_KINDS = ['refund', 'capture'];

    /** OperationClass case name, such as NORMAL_WRITE. */
    public string $class;

    /**
     * @param string $class an OperationClass case name or value; kept as the case name
     * @param string $connector connector id from its manifest; '' for a package operation outside any connector
     * @param ?string $money one of MONEY_KINDS, only on a FINANCIAL_WRITE operation
     */
    public function __construct(
        public string $operation,
        string $class,
        public string $scope,
        public int $schemaVersion = 1,
        public string $connector = '',
        public ?string $money = null,
    ) {
        if (trim($operation) === '' || trim($scope) === '') {
            throw new \InvalidArgumentException('An operation descriptor needs an operation name and a scope.');
        }

        $this->class = OperationClass::parse($class)?->name
            ?? throw new \InvalidArgumentException("Unknown operation class {$class}.");

        if ($schemaVersion < 1) {
            throw new \InvalidArgumentException('A schema version is positive.');
        }

        if ($money !== null && ($this->class !== OperationClass::FINANCIAL_WRITE->name || !in_array($money, self::MONEY_KINDS, true))) {
            throw new \InvalidArgumentException("Operation {$operation}: the money kind is refund or capture, and only on a FINANCIAL_WRITE operation.");
        }
    }

    public function operationClass(): OperationClass
    {
        return OperationClass::parse($this->class);
    }

    /** @return array{operation: string, class: string, scope: string, schema_version: int, money?: string} */
    public function toArray(): array
    {
        return ['operation' => $this->operation, 'class' => $this->class, 'scope' => $this->scope, 'schema_version' => $this->schemaVersion]
            + ($this->money === null ? [] : ['money' => $this->money]);
    }
}
