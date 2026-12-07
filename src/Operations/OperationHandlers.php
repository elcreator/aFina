<?php

namespace Elcreator\aFina\Operations;

use Illuminate\Container\Container;

/** Which registered operations can be run on an operator's request, and by what. */
final class OperationHandlers
{
    /** @var array<string, OperationHandlerInterface|class-string<OperationHandlerInterface>> */
    private array $handlers = [];

    /**
     * @param string $connector connector id from its manifest; '' for a package operation
     * @param OperationHandlerInterface|class-string<OperationHandlerInterface> $handler a class is built on first use
     */
    public function register(string $connector, string $operation, OperationHandlerInterface|string $handler): void
    {
        $key = $connector . "\0" . $operation;

        if (isset($this->handlers[$key])) {
            throw new \InvalidArgumentException("Operation {$connector}:{$operation} already has a handler.");
        }

        $this->handlers[$key] = $handler;
    }

    public function has(string $connector, string $operation): bool
    {
        return isset($this->handlers[$connector . "\0" . $operation]);
    }

    public function get(string $connector, string $operation): ?OperationHandlerInterface
    {
        $key = $connector . "\0" . $operation;
        $handler = $this->handlers[$key] ?? null;

        if (is_string($handler)) {
            $handler = $this->handlers[$key] = Container::getInstance()->make($handler);
        }

        return $handler instanceof OperationHandlerInterface ? $handler : null;
    }
}
