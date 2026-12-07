<?php

namespace Elcreator\aFina\Mcp;

/**
 * The manager a tool call acts for: eMCP runs the call as the token owner, so the identity is
 * `evo()->getLoginUserID('mgr')` and nothing else; no tool takes a user from its arguments.
 * Permissions are the manager's own (`evo()->hasPermission()`), checked again inside every tool
 * on top of eMCP's RequiresPermission entry gate.
 */
final class Access
{
    public function __construct(public readonly int $userId)
    {
    }

    public static function current(): self
    {
        return new self((int) evo()->getLoginUserID('mgr'));
    }

    /** The actor recorded by DeliveryOperations, LocalAuthorization and erasures. */
    public function actorId(): string
    {
        return 'mcp:' . $this->userId;
    }

    public function can(string $permission): bool
    {
        return $this->userId > 0 && (bool) evo()->hasPermission($permission, 'mgr');
    }

    /**
     * @param string ...$permissions any one of them is enough
     * @throws McpFailure forbidden
     */
    public function require(string ...$permissions): void
    {
        if ($this->userId <= 0) {
            throw McpFailure::forbidden('No manager identity: aFina tools act only for a signed-in manager.');
        }

        foreach ($permissions as $permission) {
            if ($this->can($permission)) {
                return;
            }
        }

        throw McpFailure::forbidden('The manager lacks the permission ' . implode(' or ', $permissions) . '.');
    }
}
