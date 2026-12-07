<?php

namespace Elcreator\aFina\Mcp;

use Elcreator\aFina\Security\Permissions;

/**
 * The manager a tool call acts for: eMCP runs the call as the token owner, so the identity is
 * `evo()->getLoginUserID('mgr')` and nothing else; no tool takes a user from its arguments.
 * Permissions are the manager's own (`evo()->hasPermission()`), checked again inside every tool
 * on top of eMCP's RequiresPermission entry gate. Like that gate, the Administrator role (1)
 * passes for the keys a tool is gated by (afina_view, afina_manage) without an explicit grant;
 * refund and capture stay an explicit grant even for role 1.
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
        if ($this->userId <= 0) {
            return false;
        }

        return (in_array($permission, Permissions::ADMINISTRATOR_DEFAULTS, true) && $this->isAdministrator())
            || (bool) evo()->hasPermission($permission, 'mgr');
    }

    /** Role 1, read as eMCP's permission gate reads it: from the session eMCP set up for the token owner. */
    private function isAdministrator(): bool
    {
        return (int) ($_SESSION['mgrRole'] ?? 0) === 1;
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
