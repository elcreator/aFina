<?php

namespace Elcreator\aFina\Connections;

use Elcreator\aFina\Support\ReceiptTimes;
use Carbon\Carbon;
use Elcreator\aFina\Security\Crypt;
use Elcreator\aFina\Security\CryptException;
use Elcreator\aFina\Security\SecretMask;
use Elcreator\aFina\Settings\Kinds\ConnectionSettingKind;
use Elcreator\aFina\Settings\SettingDecision;
use Elcreator\aFina\Settings\SettingRecorder;
use Elcreator\aFina\Settings\SettingState;
use Elcreator\aFina\Support\EventTime;
use Illuminate\Container\Container;
use Illuminate\Database\Connection as DbConnection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Storage for `afina_connections`. Credentials are encrypted with {@see Crypt},
 * bound to the connection id, and only ever leave through {@see credentials()}
 * for the active connector; every other method returns credential-free models.
 */
final class ConnectionRepository
{
    private const TABLE = 'afina_connections';
    private const STATUS_REASON_BYTES = 255;
    private const POLL_LEASE = ['lease_token', 'lease_until', 'lease_until_ts'];

    /**
     * Tables whose rows copy their connection's account key, by connection id ... Payments, transactions and
     * subscriptions are never written under a provisional key (Finance refuses or quarantines), so not listed.
     */
    private const ACCOUNT_ROWS_BY_CONNECTION = ['afina_operations', 'afina_finance_webhook_receipts', 'afina_decision_evidence'];
    /** ... and by provider, account key and environment. */
    private const ACCOUNT_ROWS_BY_SCOPE = ['afina_facts', 'afina_event_aliases'];

    /**
     * The connection an automatic test is asking about in this process, see observing(). Static, as a package may
     * hold a repository of its own.
     *
     * @var array{id: string, refused: bool, as: ?string, until: ?\DateTimeImmutable, dropped: list<string>}|null
     */
    private static ?array $observed = null;

    /** @param ?SettingRecorder $recorder keeps the versions of the settings; null keeps none */
    public function __construct(private Crypt $crypt, private ?SettingRecorder $recorder = null)
    {
    }

    /**
     * Whether the kernel tables exist: false on a fresh install before the migrations ran, for registration code that
     * runs on every request. Static, so it needs no encryption key either.
     */
    public static function installed(): bool
    {
        return DB::connection()->getSchemaBuilder()->hasTable(self::TABLE);
    }

    public function get(string $id): Connection
    {
        $row = $this->db()->table(self::TABLE)->where('id', $id)->first();

        return $row ? $this->hydrate($row) : throw new ConnectionException("Connection {$id} not found.");
    }

    /** Resolves a webhook URL token; unknown tokens are indistinguishable from missing connections. */
    public function getByPublicId(string $publicId): Connection
    {
        $row = $this->db()->table(self::TABLE)->where('public_id', $publicId)->first();

        return $row ? $this->hydrate($row) : throw new ConnectionException('Connection not found.');
    }

    /** @return list<Connection> */
    public function list(?string $provider = null, ?string $status = null): array
    {
        $query = $this->db()->table(self::TABLE)->orderBy('created_at')->orderBy('id');

        if ($provider !== null) {
            $query->where('provider', $provider);
        }

        if ($status !== null) {
            $query->where('status', $status);
        }

        return $query->get()->map(fn ($row) => $this->hydrate($row))->all();
    }

    public function upsert(ConnectionChange $change): Connection
    {
        if (!in_array($change->status, Connection::STATUSES, true)) {
            throw new ConnectionException("Unknown connection status {$change->status}.");
        }

        return $this->db()->transaction(function (DbConnection $db) use ($change) {
            $row = $change->provisionalAccount ? null : $db->table(self::TABLE)
                ->where('provider', $change->provider)
                ->where('account_key', $change->accountKey)
                ->where('environment', $change->environment)
                ->lockForUpdate()
                ->first();

            if ($row === null) {
                $id = (string) Str::uuid();
                $now = Carbon::now();
                $db->table(self::TABLE)->insert([
                    // Unique per connection: the binding index allows many waiting for their account.
                    'account_key' => $change->provisionalAccount ? Connection::provisionalAccountKey($id) : $change->accountKey,
                    'account_key_bound_at' => $change->provisionalAccount ? null : self::utc($now),
                    'id' => $id,
                    'public_id' => (string) Str::uuid(),
                    'managed_by' => $change->configKey === null ? 'ui' : 'config',
                    'provider' => $change->provider,
                    'type' => $change->type,
                    'environment' => $change->environment,
                    'status' => $change->status,
                    'config' => $change->config === null ? null : json_encode($change->config, JSON_THROW_ON_ERROR),
                    'config_key' => $change->configKey,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                $created = $this->get($id);
                $this->recordSettings($created, new SettingState(null), $this->settingState($created, $change->secrets), $change->decision);

                return $created;
            }

            if ($change->expectedRevision !== (int) $row->config_revision) {
                throw new RevisionConflictException("Connection {$row->id} changed: revision conflict.");
            }

            if ($row->managed_by === 'config' && $change->configKey !== $row->config_key) {
                throw new ConnectionException("Connection {$row->id} is configuration-managed.");
            }

            if ($row->managed_by === 'ui' && $change->configKey !== null) {
                throw new ConnectionException("Connection {$row->id} is managed in the UI.");
            }

            // An automatic test that stores settings gives back the status it was shown; the stored one may be a newer pause.
            $observed = (self::$observed['id'] ?? null) === $row->id && in_array($change->status, ConnectionCheck::RESULTS, true);
            $status = $observed ? $row->status : $change->status;
            $update = [
                'status' => $status,
                'config_revision' => (int) $row->config_revision + 1,
                'updated_at' => Carbon::now(),
            ];

            if ($status !== $row->status) {
                // A reason from an earlier transitionStatus() would describe a status that no longer holds.
                $update['status_reason'] = null;
                $update['status_changed_at'] = self::utc(Carbon::now());
            }

            if ($change->config !== null) {
                $update['config'] = json_encode($change->config, JSON_THROW_ON_ERROR);
            }


            try {
                $before = $this->settingState($this->hydrate($row), $change->secrets);
            } catch (\JsonException) {
                // Broken settings are replaced like any others; the history cannot show them.
                $before = new SettingState(null);
            }

            $db->table(self::TABLE)->where('id', $row->id)->update($update);
            $updated = $this->get($row->id);
            $this->recordSettings($updated, $before, $this->settingState($updated, $change->secrets), $change->decision);

            return $updated;
        });
    }

    /**
     * The public settings of a connection as the settings history sees them. The state carries the stored secrets, so
     * that one copied into a public setting is hidden: never show or keep it as it is.
     *
     * @param list<string> $supplied secrets about to be stored with it
     */
    public function settingState(Connection $connection, #[\SensitiveParameter] array $supplied = []): SettingState
    {
        try {
            $secrets = $this->recorder?->installed() !== true || !$connection->hasCredentials() ? [] : array_values(array_filter($this->readCredentials($connection->id()), 'is_string'));
        } catch (CryptException|\JsonException|\TypeError) {
            // Unreadable secrets cannot be compared; names and shapes still hide the rest.
            $secrets = [];
        }

        $file = $connection->managedBy() === 'config';

        return new SettingState($connection->config(), $connection->configRevision(), $file ? SettingState::FILE : SettingState::MANAGER,
            $connection->provider() . ' ' . $connection->accountKey() . ' (' . $connection->environment() . ')',
            $file ? "the entry {$connection->configKey()} of the connections, then afina:connections:sync" : '', [...$secrets, ...$supplied]);
    }

    private function recordSettings(Connection $connection, SettingState $before, SettingState $after, ?SettingDecision $decision): void
    {
        $this->recorder?->record(ConnectionSettingKind::key($connection), $before, $after,
            $decision ?? new SettingDecision(origin: $connection->managedBy() === 'config' ? SettingDecision::FILE : SettingDecision::DIRECT));
    }

    /**
     * Moves the connection to another status without touching its config, credentials or
     * config_revision, so a form open in the UI still saves afterwards. For connectors and
     * background processes: needs_reauth after a revoked token, active after a successful
     * re-check. The reason (a short code or plain text, scrubbed of the connection's credential
     * values and other secrets and cut to 255 bytes) and the time are kept with the connection until the next status change. Keep
     * codes under 32 characters: a longer unbroken run looks like a token and is masked.
     *
     * A connection already in $to is returned as it is, keeping the first reason and time,
     * so several workers reporting the same failure change it once.
     *
     * @param ?list<string> $expectFrom statuses the connection may be in now; null allows any
     * @throws \InvalidArgumentException for an unknown status in $to or $expectFrom, or an empty $expectFrom
     * @throws StatusTransitionException when the current status is not in $expectFrom; nothing changed
     * @throws ConnectionException when the connection does not exist
     */
    public function transitionStatus(string $id, string $to, ?string $reason = null, ?array $expectFrom = null): Connection
    {
        if (!in_array($to, Connection::STATUSES, true)) {
            throw new \InvalidArgumentException("Unknown connection status {$to}.");
        }

        if ($expectFrom !== null) {
            if ($expectFrom === []) {
                throw new \InvalidArgumentException('expectFrom lists no status; pass null to allow any.');
            }

            foreach ($expectFrom as $status) {
                if (!is_string($status) || !in_array($status, Connection::STATUSES, true)) {
                    throw new \InvalidArgumentException('Unknown connection status in expectFrom: ' . (is_string($status) ? $status : get_debug_type($status)) . '.');
                }
            }
        }

        return $this->withLock($id, function (Connection $connection) use ($id, $to, $reason, $expectFrom) {
            $observed = self::$observed !== null && self::$observed['id'] === $id && in_array($to, ConnectionCheck::RESULTS, true);

            if ($observed && $to === 'needs_reauth') {
                self::$observed['refused'] = true;
            }

            if ($connection->status() === $to) {
                return $connection;
            }

            if ($expectFrom !== null && !in_array($connection->status(), $expectFrom, true)) {
                throw new StatusTransitionException($id, $connection->status(), $to, array_values($expectFrom));
            }

            // Also when it was paused or disabled meanwhile: the stored status is never the package's here.
            if ($observed) {
                // Only out of `error`, which some checks leave before they ask the service.
                if ($connection->status() !== 'error' || !in_array($to, ['active', 'degraded'], true)) {
                    return $connection;
                }

                self::$observed['as'] = $to;

                return $this->get($id);
            }

            $this->moveStatus($id, $to, $reason);

            return $this->get($id);
        });
    }

    /**
     * Runs the check of a package for an automatic test, which must never stop a connection: a status the package sets
     * from within it (an OAuth refresh that was refused, a check that reports by itself) is not kept. A connection
     * in `error` may leave it while it is asked, for this process only: the stored status stays `error`, so no other
     * worker uses the connection and a run that dies leaves nothing behind.
     *
     * @template T
     * @param callable(): T $check
     * @return array{T, bool, ?\DateTimeImmutable} its answer, whether the package asked for `needs_reauth`, and the end of a rate
     *     limit it reported
     */
    public function observing(Connection $connection, callable $check): array
    {
        $outer = self::$observed;
        self::$observed = ['id' => $connection->id(), 'refused' => false, 'as' => null, 'until' => null, 'dropped' => []];

        try {
            return [$check(), self::$observed['refused'], self::$observed['until']];
        } finally {
            self::$observed = $outer;
        }
    }

    /**
     * Gives up an access token for the automatic test of this connection only, leaving it stored.
     *
     * @return bool false outside such a test: the caller then clears the stored token itself
     */
    public function dropInTest(string $id, #[\SensitiveParameter] string $token): bool
    {
        if ((self::$observed['id'] ?? null) !== $id) {
            return false;
        }

        self::$observed['dropped'][] = hash('sha256', $token);

        return true;
    }

    /** Whether the running automatic test of this connection gave this access token up, see dropInTest(). */
    public function droppedInTest(string $id, #[\SensitiveParameter] string $token): bool
    {
        return (self::$observed['id'] ?? null) === $id && in_array(hash('sha256', $token), self::$observed['dropped'], true);
    }

    /** The status an automatic test of this process sees instead of the stored `error`; null for the stored one. */
    private static function seenAs(object $row): ?string
    {
        return $row->status === 'error' && (self::$observed['id'] ?? null) === $row->id ? self::$observed['as'] : null;
    }

    /** The stored window, or a later one reported during the automatic test of this process. */
    private static function seenThrottle(object $row): ?\DateTimeImmutable
    {
        $stored = self::readTime($row->throttled_until ?? null);
        $reported = (self::$observed['id'] ?? null) === $row->id ? self::$observed['until'] : null;

        return $reported !== null && ($stored === null || $stored < $reported) ? $reported : $stored;
    }

    /** Status, scrubbed reason and time of change in one write; the caller holds the row lock. */
    private function moveStatus(string $id, string $to, ?string $reason): void
    {
        $reason = $reason === null ? '' : $this->statusReason($id, $reason);

        $now = Carbon::now();
        $this->db()->table(self::TABLE)->where('id', $id)->update([
            'status' => $to,
            'status_reason' => $reason === '' ? null : $reason,
            'status_changed_at' => self::utc($now),
            'updated_at' => $now,
        ]);
    }

    /**
     * Records that the provider asked to wait until $until (a rate limit, a Retry-After).
     * The window only grows: an earlier $until than a stored one that has not passed yet
     * changes nothing, so workers that got different Retry-After values keep the longest.
     * Null lifts the window. Stored in UTC with milliseconds; config_revision is untouched.
     * The kernel does not act on it: callers check Connection::isThrottled() themselves.
     *
     * During an automatic test of this connection nothing is stored or lifted: a window reported then is seen by this
     * process only and moves the next test, see observing().
     *
     * @throws ConnectionException when the connection does not exist
     */
    public function throttle(string $id, ?\DateTimeInterface $until): Connection
    {
        $until = $until === null ? null : self::toMilliseconds($until);

        if ((self::$observed['id'] ?? null) === $id) {
            if ($until !== null && (self::$observed['until'] === null || self::$observed['until'] < $until)) {
                self::$observed['until'] = $until;
            }

            return $this->get($id);
        }

        return $this->withLock($id, function (Connection $connection) use ($id, $until) {
            $stored = $connection->throttledUntil();

            if ($until === null ? $stored === null : ($stored !== null && $stored >= $until && $connection->isThrottled())) {
                return $connection;
            }

            $this->db()->table(self::TABLE)->where('id', $id)->update([
                'throttled_until' => $until === null ? null : self::utc($until),
                'updated_at' => Carbon::now(),
            ]);

            return $this->get($id);
        });
    }

    /** Runs the effect inside a transaction holding a row lock on the connection. */
    public function withLock(string $id, callable $effect): mixed
    {
        return $this->db()->transaction(function (DbConnection $db) use ($id, $effect) {
            $row = $db->table(self::TABLE)->where('id', $id)->lockForUpdate()->first();

            if ($row === null) {
                throw new ConnectionException("Connection {$id} not found.");
            }

            return $effect($this->hydrate($row));
        });
    }

    /**
     * Moves a connection between direct and hosted mode, or hands polling between the
     * instance and the service, in one locked write. Any change needs the hosted side's
     * acknowledgement for this exact target and revision, and polling leaves the
     * instance only while no local poller holds a live checkpoint lease, so two pollers
     * are never active at once. Requesting the current state changes nothing.
     *
     * Account, environment and financial authority stay as they are; no effect is rerun.
     *
     * @throws SyncModeException when refused; the connection is then unchanged
     */
    public function switchSyncMode(SyncModeSwitch $switch, ?HandoverAcknowledgement $acknowledgement): Connection
    {
        return $this->withLock($switch->connectionId, function (Connection $connection) use ($switch, $acknowledgement) {
            $id = $connection->id();

            if ($connection->configRevision() !== $switch->expectedRevision) {
                throw new SyncModeException("Connection {$id} changed: revision conflict.");
            }

            if ($connection->syncMode() === $switch->syncMode && $connection->pollingOwner() === $switch->pollingOwner) {
                return $connection;
            }

            if ($acknowledgement === null) {
                throw new SyncModeException("Connection {$id}: the switch was not acknowledged by the hosted side.");
            }

            if (!$acknowledgement->matches($switch)) {
                throw new SyncModeException("Connection {$id}: the acknowledgement is for another switch or revision.");
            }

            if ($connection->pollsLocally() && $switch->pollingOwner !== Connection::POLL_INSTANCE && $this->hasLivePollLease($id)) {
                throw new SyncModeException("Connection {$id}: a local poller is still running; retry after it finishes.");
            }

            $this->db()->table(self::TABLE)->where('id', $id)->update([
                'sync_mode' => $switch->syncMode,
                'polling_owner' => $switch->pollingOwner,
                'config_revision' => $connection->configRevision() + 1,
                'updated_at' => Carbon::now(),
            ]);

            return $this->get($id);
        });
    }

    /**
     * Merges secret values into the stored credentials (a null value removes a key)
     * if the credentials revision still matches.
     *
     * @param array<string, string|null> $update
     */
    public function replaceCredentials(string $id, int $expectedRevision, array $update): Connection
    {
        return $this->withLock($id, function (Connection $connection) use ($id, $expectedRevision, $update) {
            if ($connection->credentialsRevision() !== $expectedRevision) {
                throw new RevisionConflictException("Connection {$id} credentials changed: revision conflict.");
            }

            $values = array_merge($this->readCredentials($id), $update);
            $values = array_filter($values, static fn ($value) => $value !== null);

            $this->db()->table(self::TABLE)->where('id', $id)->update([
                'credentials' => $values === [] ? null : $this->crypt->encrypt(json_encode($values, JSON_THROW_ON_ERROR), $this->context($id)),
                'credentials_revision' => $expectedRevision + 1,
                'updated_at' => Carbon::now(),
            ]);

            return $this->get($id);
        });
    }

    /**
     * Merges the OAuth keys aFina itself writes (OAuth\OAuthCredentials::KEYS: tokens, the registered client) into
     * the stored credentials, a null value removing one, without raising `credentials_revision`: a token refresh never
     * makes a manager's open form conflict. Under the row lock, so a secret saved meanwhile is kept, and vice versa.
     *
     * @param array<string, ?string> $update
     * @throws \InvalidArgumentException for any other key
     */
    public function replaceOAuthCredentials(string $id, array $update): Connection
    {
        foreach ($update as $key => $value) {
            if (!in_array($key, OAuth\OAuthCredentials::KEYS, true) || ($value !== null && !is_string($value))) {
                throw new \InvalidArgumentException('Only the OAuth keys aFina manages are written here, as strings.');
            }
        }

        return $this->withLock($id, function () use ($id, $update) {
            $values = array_filter(array_merge($this->readCredentials($id), $update), static fn ($value) => $value !== null);

            $this->db()->table(self::TABLE)->where('id', $id)->update([
                'credentials' => $values === [] ? null : $this->crypt->encrypt(json_encode($values, JSON_THROW_ON_ERROR), $this->context($id)),
                'updated_at' => Carbon::now(),
            ]);

            return $this->get($id);
        });
    }

    /**
     * Decrypted credentials, for the active connector only. A value stored under
     * an old key is rewritten under the current one.
     *
     * @return array<string, string>
     */
    public function credentials(string $id): array
    {
        return $this->withLock($id, function () use ($id) {
            $values = $this->readCredentials($id);
            $this->rewriteIfStale($id);

            return $values;
        });
    }

    /**
     * Rewrites every row still encrypted under a previous key. Rows that cannot
     * be read are reported by id and left untouched.
     *
     * @return array{rewritten: int, current: int, unreadable: list<string>}
     */
    public function rotateCredentials(): array
    {
        $report = ['rewritten' => 0, 'current' => 0, 'unreadable' => []];
        $ids = $this->db()->table(self::TABLE)->whereNotNull('credentials')->orderBy('id')->pluck('id');

        foreach ($ids as $id) {
            try {
                $rewritten = $this->withLock($id, fn () => $this->rewriteIfStale($id));
                $report[$rewritten ? 'rewritten' : 'current']++;
            } catch (CryptException) {
                $report['unreadable'][] = $id;
            }
        }

        return $report;
    }

    public function getByConfigKey(string $configKey): ?Connection
    {
        $row = $this->db()->table(self::TABLE)->where('config_key', $configKey)->first();

        return $row ? $this->hydrate($row) : null;
    }

    /** The config-managed connection of a key in `cms.settings.*.connections`, or null; same as getByConfigKey(). */
    public function findByConfigKey(string $configKey): ?Connection
    {
        return $this->getByConfigKey($configKey);
    }

    /** The connection of one binding (provider, account key, environment), or null; there is at most one. */
    public function find(string $provider, string $accountKey, string $environment): ?Connection
    {
        $row = $this->db()->table(self::TABLE)
            ->where('provider', $provider)
            ->where('account_key', $accountKey)
            ->where('environment', $environment)
            ->first();

        return $row ? $this->hydrate($row) : null;
    }

    /**
     * Replaces the provisional account key of a connection with its real one, once: only while it is still
     * provisional (compare-and-set), and in one transaction with the rows that copied the provisional key, so
     * payments, facts and receipts recorded before stay with their connection; payment webhooks that waited for the
     * binding are released to the receipts run. Call under withLock(). Writers of
     * those rows resolve a provisional key under the same row lock (currentAccountKey()), so none is left behind.
     *
     * @return bool false when the connection is bound already (nothing changed)
     * @throws \Illuminate\Database\UniqueConstraintViolationException when another connection, fact or receipt holds
     *         the key meanwhile; the transaction is then rolled back
     */
    public function bindAccountKey(Connection $connection, string $accountKey): bool
    {
        $db = $this->db();

        return $db->transaction(function (DbConnection $db) use ($connection, $accountKey) {
            $old = $connection->accountKey();
            $bound = $db->table(self::TABLE)->where('id', $connection->id())->where('account_key', $old)->whereNull('account_key_bound_at')
                ->update(['account_key' => $accountKey, 'account_key_bound_at' => self::utc(Carbon::now()), 'updated_at' => Carbon::now()]);

            if ($bound !== 1) {
                return false;
            }

            foreach (self::ACCOUNT_ROWS_BY_CONNECTION as $table) {
                $db->table($table)->where('connection_id', $connection->id())->where('account_key', $old)->update(['account_key' => $accountKey]);
            }

            foreach (self::ACCOUNT_ROWS_BY_SCOPE as $table) {
                $db->table($table)->where('provider', $connection->provider())->where('account_key', $old)
                    ->where('environment', $connection->environment())->update(['account_key' => $accountKey]);
            }

            // Payment webhooks verified before the binding (Finance PrebindReceipts) go to the receipts run now, once:
            // the unique event key moved with them, so a provider redelivery is a duplicate. Those past the waiting
            // limit stay for the receipts run to time out, even when it has not run yet.
            $now = Carbon::now();
            $app = Container::getInstance();
            $days = max(1, (int) ($app->bound('config') ? $app['config']->get('cms.settings.aFina.finance.awaiting_binding_days', 7) : 7));
            ReceiptTimes::arrived($db->table('afina_finance_webhook_receipts'), $now->copy()->subDays($days), false, $db->getName())
                ->where('connection_id', $connection->id())->where('status', 'quarantined')->where('last_error_code', 'awaiting_binding')
                ->update(['status' => 'received', 'last_error_code' => null, 'attempts' => 0, 'next_at' => $now, 'updated_at' => $now]
                    + ReceiptTimes::at('quarantined_at', null, $db->getName()));

            return true;
        });
    }

    /**
     * The key to store for an account key a writer loaded earlier: a provisional key becomes the real one if it was
     * bound meanwhile. Locks the connection row as bindAccountKey() does, so call it first in the writer's transaction,
     * on the connection the rows are written to; a bound key never changes and is returned as is.
     */
    public static function currentAccountKey(DbConnection $db, string $accountKey): string
    {
        if (!str_starts_with($accountKey, Connection::PROVISIONAL_ACCOUNT_PREFIX)) {
            return $accountKey;
        }

        $id = substr($accountKey, strlen(Connection::PROVISIONAL_ACCOUNT_PREFIX));
        $current = $db->table(self::TABLE)->where('id', $id)->lockForUpdate()->value('account_key');

        return is_string($current) ? $current : $accountKey;
    }

    /**
     * Stores the outcome of a connection check and, while the connection is in a status a check
     * may move (not disabled or paused), the status it maps to. An observation, not a change of
     * settings: the config revision stays. A status move works as in transitionStatus() without
     * a reason (the stored check says why); the same status keeps its reason and time.
     *
     * A check that names the `credentials_revision` it was about is stored only while those credentials are: replaced
     * meanwhile, nothing is written, and the revision of the returned connection differs from the one checked. The
     * settings are not compared, since a provider's check may store some itself (an account snapshot).
     *
     * @param array<string, mixed> $check secret-free, see ConnectionCheck::toArray()
     */
    public function recordCheck(string $id, array $check, ?string $status): Connection
    {
        return $this->withLock($id, function (Connection $connection) use ($id, $check, $status) {
            if (isset($check['credentials_revision']) && $check['credentials_revision'] !== $connection->credentialsRevision()) {
                return $connection;
            }

            $this->db()->table(self::TABLE)->where('id', $id)->update([
                'health' => json_encode($check + ['checked_at' => Carbon::now()->utc()->format('Y-m-d\TH:i:s.v\Z')], JSON_THROW_ON_ERROR),
                'updated_at' => Carbon::now(),
            ]);

            if ($status !== null && $status !== $connection->status()
                && in_array($status, ConnectionCheck::RESULTS, true) && in_array($connection->status(), ConnectionCheck::RESULTS, true)) {
                $this->moveStatus($id, $status, null);
            }

            return $this->get($id);
        });
    }

    /** @return array<string, mixed>|null the last stored check, see recordCheck() */
    public function lastCheck(string $id): ?array
    {
        $health = $this->db()->table(self::TABLE)->where('id', $id)->value('health');
        $decoded = is_string($health) ? json_decode($health, true) : null;

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * Removes the connection, its credentials and its checkpoints (poll cursors no other connection
     * can use) if the config revision still matches. Its mappings stay, as mappings are never deleted
     * (MappingRepository), and so do its webhook receipts, the raw evidence kept under the retention
     * policy; nothing reaches either through a connection id that is gone.
     */
    public function delete(string $id, int $expectedRevision, ?SettingDecision $decision = null): void
    {
        $this->withLock($id, function (Connection $connection) use ($id, $expectedRevision, $decision) {
            if ($connection->configRevision() !== $expectedRevision) {
                throw new RevisionConflictException("Connection {$id} changed: revision conflict.");
            }

            // Pollers take their lease on these rows under a row lock: holding them closes the gap
            // between the manager's blocker check and the delete.
            $cursors = $this->db()->table('afina_checkpoints')->where('connection_id', $id)->lockForUpdate()->get(self::POLL_LEASE);

            if ($cursors->contains(self::pollLeaseLive(...))) {
                throw new ConnectionBusyException("Connection {$id}: a poller holds its checkpoint lease.");
            }

            $this->recordSettings($connection, $this->settingState($connection), new SettingState(null, $connection->configRevision()), $decision);
            $this->db()->table('afina_checkpoints')->where('connection_id', $id)->delete();

            if ($this->db()->getSchemaBuilder()->hasTable(ConnectionChecks::TABLE)) {
                $this->db()->table(ConnectionChecks::TABLE)->where('connection_id', $id)->delete();
            }

            $this->db()->table(self::TABLE)->where('id', $id)->delete();
        });
    }

    private function rewriteIfStale(string $id): bool
    {
        $stored = $this->db()->table(self::TABLE)->where('id', $id)->value('credentials');

        if ($stored === null || !$this->crypt->needsRotation($stored, $this->context($id))) {
            return false;
        }

        // Compare-and-swap on the old ciphertext so a concurrent replace is never overwritten.
        return $this->db()->table(self::TABLE)->where('id', $id)->where('credentials', $stored)
            ->update(['credentials' => $this->crypt->rotate($stored, $this->context($id))]) === 1;
    }

    /** @return array<string, string> */
    private function readCredentials(string $id): array
    {
        $stored = $this->db()->table(self::TABLE)->where('id', $id)->value('credentials');

        if ($stored === null) {
            return [];
        }

        return json_decode($this->crypt->decrypt($stored, $this->context($id)), true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * Masks the connection's own credential values (also URL- and JSON-escaped) before the generic
     * redaction, which misses short ones. Unreadable credentials cannot be checked: no reason is kept.
     */
    private function statusReason(string $id, string $reason): string
    {
        try {
            $values = array_values(array_filter(array_map('strval', $this->readCredentials($id)), static fn (string $v) => $v !== ''));
        } catch (CryptException|\JsonException) {
            return '';
        }

        $secrets = [];

        foreach ($values as $value) {
            array_push($secrets, $value, rawurlencode($value), urlencode($value), substr(json_encode($value, JSON_UNESCAPED_UNICODE) ?: '""', 1, -1));
        }

        $secrets = array_unique($secrets);
        // Longest first, so a value containing another one is masked whole.
        usort($secrets, static fn (string $a, string $b) => strlen($b) <=> strlen($a));

        return SecretMask::redact(SecretMask::scrub($reason, $secrets), self::STATUS_REASON_BYTES);
    }

    /** Whether a local poller holds a checkpoint lease of the connection that has not run out. */
    public function hasLivePollLease(string $id): bool
    {
        return $this->db()->table('afina_checkpoints')
            ->where('connection_id', $id)
            ->whereNotNull('lease_token')
            ->get(self::POLL_LEASE)
            ->contains(self::pollLeaseLive(...));
    }

    /** A lease without an end counts as live, and of two ends the later: two pollers must never run at once. */
    private static function pollLeaseLive(object $checkpoint): bool
    {
        return $checkpoint->lease_token !== null
            && ($checkpoint->lease_until === null || EventTime::read($checkpoint, 'lease_until', EventTime::LATER) >= Carbon::now());
    }

    private function context(string $id): string
    {
        return 'connection:' . $id;
    }

    private function hydrate(object $row): Connection
    {
        return new Connection(
            $row->id,
            $row->provider,
            $row->type,
            $row->environment,
            $row->account_key,
            self::seenAs($row) ?? $row->status,
            $row->config === null ? [] : json_decode($row->config, true, 512, JSON_THROW_ON_ERROR),
            (int) $row->config_revision,
            (int) $row->credentials_revision,
            $row->config_key,
            $row->credentials !== null,
            $row->public_id,
            $row->managed_by,
            [],
            (string) ($row->sync_mode ?? Connection::SYNC_DIRECT),
            (string) ($row->polling_owner ?? Connection::POLL_INSTANCE),
            self::seenThrottle($row),
            isset($row->status_reason) ? (string) $row->status_reason : null,
            self::readTime($row->status_changed_at ?? null),
            property_exists($row, 'account_key_bound_at') && $row->account_key_bound_at === null,
        );
    }

    /** The column format of the UTC datetime(3) and timestamp(3) columns. */
    private static function utc(\DateTimeInterface $time): string
    {
        return \DateTimeImmutable::createFromInterface($time)->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.v');
    }

    private static function toMilliseconds(\DateTimeInterface $time): \DateTimeImmutable
    {
        return self::readTime(self::utc($time));
    }

    private static function readTime(mixed $value): ?\DateTimeImmutable
    {
        if ($value === null || $value === '') {
            return null;
        }

        return new \DateTimeImmutable((string) $value, new \DateTimeZone('UTC'));
    }

    private function db(): DbConnection
    {
        return DB::connection();
    }
}
