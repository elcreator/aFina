<?php

namespace Elcreator\aFina\Connections\OAuth;

use Carbon\Carbon;
use Elcreator\aFina\Security\Crypt;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;

/**
 * The `state` of the OAuth connect flow (`afina_oauth_states`): 32 random bytes, base64url, stored as a SHA-256 hash
 * only, bound to the connection, the manager who started it, the redirect URI and the client (both as hashes), with
 * the PKCE verifier encrypted next to it, and a client registered for this connect (DCR) that replaces the stored
 * one only when the callback succeeds. Valid for TTL seconds and once: consuming is one conditional UPDATE, so two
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
    /**
     * @param ?array{0: string, 1: string} $pendingClient id and secret of a client registered for this connect
     * @param ?string $returnUrl the module callback URL on the manager host the connect started from
     */
    public function issue(string $state, string $connectionId, int $userId, string $redirectUri, string $clientHash, ?string $verifier, ?array $pendingClient = null, ?string $returnUrl = null): void
    {
        $now = Carbon::now()->utc();
        $hash = hash('sha256', $state);
        $pending = $pendingClient === null ? null : $this->crypt->encrypt((string) json_encode(array_values($pendingClient)), self::pendingContext($connectionId, $redirectUri));

        $this->db()->transaction(function (ConnectionInterface $db) use ($hash, $now, $connectionId, $userId, $redirectUri, $clientHash, $verifier, $pending, $returnUrl) {
            $db->table(self::TABLE)->where('created_at', '<', $now->copy()->subDay()->format(self::FORMAT))->delete();
            $db->table(self::TABLE)->where('connection_id', $connectionId)->whereNull('consumed_at')->update(['consumed_at' => $now->format(self::FORMAT)]);
            $db->table(self::TABLE)->insert([
                'state_hash' => $hash,
                'connection_id' => $connectionId,
                'user_id' => $userId,
                'redirect_hash' => OAuthCredentials::redirectHash($redirectUri),
                'client_hash' => $clientHash,
                'verifier' => $verifier === null ? null : $this->crypt->encrypt($verifier, 'oauth-state:' . $hash),
                'pending_client' => $pending,
                'return_url' => $returnUrl === null || $returnUrl === '' || strlen($returnUrl) > 2048 ? null : $returnUrl,
                'expires_at' => $now->copy()->addSeconds(self::TTL)->format(self::FORMAT),
                'created_at' => $now->format(self::FORMAT),
            ]);
        });
    }

    /**
     * Uses the state up and returns what it is bound to.
     *
     * @return array{id: int, connection_id: string, user_id: int, redirect_hash: string, client_hash: string, verifier: ?string, pending_client: ?array{0: string, 1: string}}|string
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
            'pending_client' => $this->pending($row),
        ];
    }

    /**
     * The return URL stored with a state that is still open (not used up, not expired), without using it up; null
     * otherwise. The caller checks the URL before following it.
     */
    public function returnUrl(string $state): ?string
    {
        if (preg_match('/^[A-Za-z0-9_-]{43}$/D', $state) !== 1) {
            return null;
        }

        $row = $this->db()->table(self::TABLE)->where('state_hash', hash('sha256', $state))->whereNull('consumed_at')
            ->where('expires_at', '>', Carbon::now()->utc()->format(self::FORMAT))->first(['return_url']);

        return $row === null || $row->return_url === null ? null : (string) $row->return_url;
    }

    /**
     * The client registered for the connection's last connect with this redirect URI that did not finish, to start
     * again without registering another.
     *
     * @return ?array{0: string, 1: string}
     */
    public function pendingClient(string $connectionId, string $redirectUri): ?array
    {
        $row = $this->db()->table(self::TABLE)->where('connection_id', $connectionId)->where('redirect_hash', OAuthCredentials::redirectHash($redirectUri))
            ->whereNotNull('pending_client')->orderByDesc('id')->first();

        return $row === null ? null : $this->pending($row);
    }

    /** @return ?array{0: string, 1: string} */
    private function pending(object $row): ?array
    {
        if ($row->pending_client === null) {
            return null;
        }

        $client = json_decode($this->crypt->decrypt((string) $row->pending_client, self::pendingContext((string) $row->connection_id, null, (string) $row->redirect_hash)), true);

        return is_array($client) && is_string($client[0] ?? null) && is_string($client[1] ?? null) ? [$client[0], $client[1]] : null;
    }

    private static function pendingContext(string $connectionId, ?string $redirectUri, ?string $redirectHash = null): string
    {
        return 'oauth-client:' . $connectionId . ':' . ($redirectHash ?? OAuthCredentials::redirectHash((string) $redirectUri));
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
