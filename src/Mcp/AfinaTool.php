<?php

namespace Elcreator\aFina\Mcp;

use Elcreator\aFina\Admin\Access;
use Elcreator\aFina\Admin\AdminFailure;
use Elcreator\aFina\Admin\Operations;
use Elcreator\aFina\Security\Permissions;
use EvolutionCMS\eMCP\Contracts\HasDefinitionRevision;
use EvolutionCMS\eMCP\Contracts\RequiresPermission;
use EvolutionCMS\eMCP\Support\ToolError;
use Illuminate\Container\Container;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;

/**
 * An aFina MCP tool: one method of {@see Operations} for the manager eMCP runs the call as.
 *
 * RequiresPermission is eMCP's entry gate; Operations checks the same permission again, plus
 * the stricter ones of single calls (refund, capture). Tools that change anything also implement
 * WritesSite, destructive ones DestructiveSite. A refusal is a ToolError result with a code the
 * agent can branch on.
 */
abstract class AfinaTool extends Tool implements RequiresPermission, HasDefinitionRevision
{
    protected const PERMISSION = Permissions::VIEW;

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     * @throws AdminFailure
     */
    abstract protected function run(Operations $operations, array $args): array;

    public function handle(Request $request): Response|ResponseFactory
    {
        return self::respond(fn () => $this->run(self::operations(), $request->all()));
    }

    /** @param callable(): array<string, mixed> $call */
    public static function respond(callable $call): Response|ResponseFactory
    {
        try {
            return Response::structured($call());
        } catch (AdminFailure $e) {
            $payload = $e->payload();

            // An eMCP without ToolError gets the same JSON object.
            return class_exists(ToolError::class)
                ? ToolError::make($payload['error'], $payload['message'], $payload['status'], array_diff_key($payload, array_flip(['ok', 'error', 'message', 'status'])))
                : Response::error((string) json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR));
        }
    }

    /** The shared operations as the manager eMCP runs the call as, behind the eMCP write gate. */
    public static function operations(): Operations
    {
        return new Operations(Container::getInstance(), Access::current(Access::MCP), new CompatWriteGate());
    }

    public static function permission(): string|array
    {
        return static::PERMISSION;
    }

    public function definitionRevision(): string
    {
        return Operations::revision();
    }
}
