<?php

namespace Elcreator\aFina\Operations;

use Elcreator\aFina\Connectors\ConnectorRegistry;

/**
 * Operations with class and scope, read from the registered connector manifests
 * plus operations packages register directly. A manifest operation declaring
 * several scopes yields one descriptor per scope.
 *
 * Listing an operation grants nothing: local grants, policy and the operation
 * runner still decide each request.
 */
final class OperationRegistry implements OperationSourceInterface
{
    /** Local checkout descriptors only; never announced as service-command scopes. */
    public const LOCAL_ONLY_SCOPES = ['payments.initiate', 'payments.authorize'];

    /** @var array<string, OperationDescriptor> */
    private array $registered = [];

    public function __construct(private ConnectorRegistry $connectors)
    {
    }

    public function register(OperationDescriptor $descriptor): void
    {
        $key = self::key($descriptor);

        if (isset($this->registered[$key])) {
            throw new \InvalidArgumentException('Operation ' . self::label($descriptor) . ' is already registered.');
        }

        $this->registered[$key] = $descriptor;
    }

    /**
     * Every operation, ordered by connector, operation and scope.
     *
     * @return list<OperationDescriptor>
     */
    public function all(): array
    {
        $all = $this->registered;

        foreach ($this->connectors->all() as $manifest) {
            foreach ($manifest->operations as $name => $operation) {
                $class = $operation['class'] instanceof OperationClass ? $operation['class']->value : (string) $operation['class'];

                foreach (array_values(array_unique($operation['scopes'])) as $scope) {
                    $descriptor = new OperationDescriptor((string) $name, $class, (string) $scope, 1, $manifest->id, $operation['money'] ?? null);
                    $key = self::key($descriptor);

                    if (isset($all[$key])) {
                        throw new \InvalidArgumentException('Operation ' . self::label($descriptor) . ' is declared twice.');
                    }

                    $all[$key] = $descriptor;
                }
            }
        }

        ksort($all, SORT_STRING);

        return array_values($all);
    }

    /**
     * What an agent hello announces: everything except local-only scopes.
     *
     * @return list<OperationDescriptor>
     */
    public function operations(): array
    {
        return array_values(array_filter(
            $this->all(),
            static fn (OperationDescriptor $d) => !in_array($d->scope, self::LOCAL_ONLY_SCOPES, true),
        ));
    }

    /** @return list<OperationDescriptor> one per declared scope */
    public function find(string $connector, string $operation): array
    {
        return array_values(array_filter(
            $this->all(),
            static fn (OperationDescriptor $d) => $d->connector === $connector && $d->operation === $operation,
        ));
    }

    private static function key(OperationDescriptor $d): string
    {
        return $d->connector . "\0" . $d->operation . "\0" . $d->scope;
    }

    private static function label(OperationDescriptor $d): string
    {
        return ($d->connector === '' ? '' : $d->connector . ':') . $d->operation . ' (' . $d->scope . ')';
    }
}
