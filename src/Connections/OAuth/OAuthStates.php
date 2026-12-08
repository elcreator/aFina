<?php

namespace Elcreator\aFina\Connections\OAuth;

use Carbon\Carbon;
use Elcreator\aFina\Security\Crypt;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;

/**
 * The `state` of the OAuth connect flow (`afina_oauth_states`): 32 random bytes, base64url, stored as a SHA-256 hash
 * only, bound to the connection, the manager who started it, the redirect URI and the client (both as hashes), with
 * the PKCE verifier encrypted next to it. Valid for TTL seconds and once: consuming is one conditional UPDATE, so two
 * callbacks racing with the same state cannot both pass, and an expired state is used up too. Starting the
 * connection again uses up its earlier states. Rows older than a day go when a new state is issued.
 */
final class OAuthStates
{
    public const TABLE = 'afina_oauth_states';

    /** Ten minutes to approve on the provider's page. */
    public const TTL = 600;

    public const INVALID = 'state_invalid';
    public const USED = 'state_used';
    public const EXPIRED = 'state_expired';

    private const FORMAT = 'Y-m-d H:i:s';

    public function __construct(private readonly Crypt $crypt)
    {
    }

    /** A new raw state for the authorize URL; never stored as it is. */
    public static function generate(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }

    /** Stores the state with what it is bound to and uses up the connection's earlier states. */
    public function issue(string $state, string $connectionId, int $userId, string $redirectUri, string $clientHash, ?string $verifier): void
    {
        $now = Carbon::now()->utc();
        $hash = hash('sha256', $state);

        $this->db()->transaction(function (ConnectionInterface $db) use ($state, $hash, $now, $connectionId, $userId, $redirectUri, $clientHash, $verifier) {
            $db->table(self::TABLE)->where('created_at', '<', $now->copy()->subDay()->format(self::FORMAT))->delete();
            $db->table(self::TABLE)->where('connection_id', $connectionId)->whereNull('consumed_at')->update(['consumed_at' => $now->format(self::FORMAT)]);
            $db->table(self::TABLE)->insert([
                'state_hash' => $hash,
                'connection_id' => $connectionId,
                'user_id' => $userId,
                'redirect_hash' => OAuthCredentials::redirectHash($redirectUri),
                'client_hash' => $clientHash,
                'verifier' => $verifier === null ? null : $this->crypt->encrypt($verifier, 'oauth-state:' . $hash),
                'expires_at' => $now->copy()->addSeconds(self::TTL)->format(self::FORMAT),
                'created_at' => $now->format(self::FORMAT),
            ]);
        });
    }

    /**
     * Uses the state up and returns what it is bound to.
     *
     * @return array{id: int, connection_id: string, user_id: int, redirect_hash: string, client_hash: string, verifier: ?string}|string
     *     the binding, or INVALID, USED or EXPIRED
     */
    public function consume(string $state): array|string
    {
        if (preg_match('/^[A-Za-z0-9_-]{43}$/D', $state) !== 1) {
            return self::INVALID;
        }

        $hash = hash('sha256', $state);
        $row = $this->db()->table(self::TABLE)->where('state_hash', $hash)->first();

        if ($row === null) {
            return self::INVALID;
        }

        $now = Carbon::now()->utc()->format(self::FORMAT);

        if ($this->db()->table(self::TABLE)->where('id', $row->id)->whereNull('consumed_at')->update(['consumed_at' => $now]) !== 1) {
            return self::USED;
        }

        if ((string) $row->expires_at <= $now) {
            return self::EXPIRED;
        }

        return [
            'id' => (int) $row->id,
            'connection_id' => (string) $row->connection_id,
            'user_id' => (int) $row->user_id,
            'redirect_hash' => (string) $row->redirect_hash,
            'client_hash' => (string) $row->client_hash,
            'verifier' => $row->verifier === null ? null : $this->crypt->decrypt((string) $row->verifier, 'oauth-state:' . $hash),
        ];
    }

    /** Whether no later connect of the connection was started after this state. */
    public function latest(int $id, string $connectionId): bool
    {
        return !$this->db()->table(self::TABLE)->where('connection_id', $connectionId)->where('id', '>', $id)->exists();
    }

    private function db(): ConnectionInterface
    {
        return DB::connection();
    }
}
