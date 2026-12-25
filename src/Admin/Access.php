<?php

namespace Elcreator\aFina\Admin;

use Elcreator\aFina\Security\Permissions;

/**
 * The manager a call acts for: the signed-in manager of the current session
 * (`evo()->getLoginUserID('mgr')`) and nothing else; no call takes a user from its arguments.
 * The AI agent tools run as the token owner the agent server signed in, the module pages as the
 * manager of the browser session. Permissions are the manager's own (`evo()->hasPermission()`).
 * The Administrator role (1) passes for afina_view, afina_manage and afina_documents_view without an explicit grant;
 * refund and capture stay an explicit grant even for role 1.
 *
 * The channel names where a change came from in the audit trail: `mcp:<id>` or `manager:<id>`.
 */
final class Access
{
    public const MCP = 'mcp';
    public const MANAGER = 'manager';

    public function __construct(public readonly int $userId, public readonly string $channel = self::MANAGER)
    {
    }

    public static function current(string $channel): self
    {
        return new self((int) evo()->getLoginUserID('mgr'), $channel);
    }

    /** Whether a recorded actor id is an agent's: `mcp:<id>`. */
    public static function isAgent(string $actor): bool
    {
        return stripos(ltrim($actor), self::MCP . ':') === 0;
    }

    /** The actor recorded by DeliveryOperations, mappings, LocalAuthorization and erasures. */
    public function actorId(): string
    {
        return $this->channel . ':' . $this->userId;
    }

    public function can(string $permission): bool
    {
        if ($this->userId <= 0) {
            return false;
        }

        return (in_array($permission, Permissions::ADMINISTRATOR_DEFAULTS, true) && $this->isAdministrator())
            || (bool) evo()->hasPermission($permission, 'mgr');
    }

    /** Role 1, read from the manager session (the agent server sets one up for the token owner). */
    private function isAdministrator(): bool
    {
        return (int) ($_SESSION['mgrRole'] ?? 0) === 1;
    }

    /**
     * @param string ...$permissions any one of them is enough
     * @throws AdminFailure forbidden
     */
    public function require(string ...$permissions): void
    {
        if ($this->userId <= 0) {
            throw AdminFailure::forbidden('No manager identity: aFina acts only for a signed-in manager.');
        }

        foreach ($permissions as $permission) {
            if ($this->can($permission)) {
                return;
            }
        }

        throw AdminFailure::forbidden('The manager lacks the permission ' . implode(' or ', $permissions) . '.');
    }
}
