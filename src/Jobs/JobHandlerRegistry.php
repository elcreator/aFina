<?php

namespace Elcreator\aFina\Jobs;

use Illuminate\Container\Container;

/**
 * The job types this process knows: one shared registry for polling, exports, reconciliation and
 * provider follow-up jobs. Register in a service provider's `register()`, in every process that
 * enqueues or drains the type.
 */
final class JobHandlerRegistry
{
    /** @var array<string, array{handler: JobHandlerInterface|class-string<JobHandlerInterface>, version: int}> */
    private array $types = [];

    /**
     * @param JobHandlerInterface|class-string<JobHandlerInterface> $handler a class is resolved from the container on first use
     * @param int $schemaVersion newest payload version the handler reads; older versions are accepted too
     */
    public function register(string $type, JobHandlerInterface|string $handler, int $schemaVersion = 1): void
    {
        if (!preg_match('/^[a-z0-9][a-z0-9._:-]{0,127}$/i', $type) || $schemaVersion < 1) {
            throw new JobException("Invalid job type registration: {$type}.");
        }

        $this->types[$type] = ['handler' => $handler, 'version' => $schemaVersion];
    }

    public function has(string $type): bool
    {
        return isset($this->types[$type]);
    }

    /** @return list<string> */
    public function types(): array
    {
        return array_keys($this->types);
    }

    public function schemaVersion(string $type): ?int
    {
        return $this->types[$type]['version'] ?? null;
    }

    public function handler(string $type): ?JobHandlerInterface
    {
        if (!isset($this->types[$type])) {
            return null;
        }

        $handler = $this->types[$type]['handler'];

        if (is_string($handler)) {
            $handler = Container::getInstance()->make($handler);

            if (!$handler instanceof JobHandlerInterface) {
                throw new JobException("The handler of job type {$type} does not implement JobHandlerInterface.");
            }

            $this->types[$type]['handler'] = $handler;
        }

        return $handler;
    }

    /** Throws unless the request's type is registered and its schema version supported. */
    public function validate(JobRequest $request): JobHandlerInterface
    {
        $version = $this->schemaVersion($request->type);

        if ($version === null) {
            throw new JobException("No handler is registered for job type {$request->type}.");
        }

        if ($request->schemaVersion > $version) {
            throw new JobException("Job type {$request->type} reads schema versions up to {$version}, not {$request->schemaVersion}.");
        }

        return $this->handler($request->type);
    }
}
