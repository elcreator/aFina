<?php

namespace Elcreator\aFina\Connections;

use Carbon\Carbon;
use Elcreator\aFina\Events\Timestamp;
use Elcreator\aFina\Security\SecretMask;
use Illuminate\Container\Container;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * When each connection was tested, by hand or automatically ({@see AutomaticChecks}), when it last worked and when the
 * next automatic test is planned. It is a record beside the status: a failed test kept here never changes the status.
 */
final class ConnectionChecks
{
    public const TABLE = 'afina_connection_checks';

    public const OK = 'ok';
    public const NO_ANSWER = 'no_answer';
    public const REFUSED = 'refused';
    public const UNTESTABLE = 'untestable';
    public const UNCLEAR = 'unclear';

    public const AUTOMATIC = 'automatic';
    public const HAND = 'hand';

    /** Statuses the automatic test looks at. */
    public const TESTED = ['active', 'degraded', 'error'];

    /** A claim ends after this; longer than any one check should take. */
    public const LEASE = 900;

    private const HOUR = 3600;
    private const DAY = 86400;

    /** Seconds to the next try after the first and the second failed one; daily from then on. */
    private const PAUSES = [1 => self::HOUR, 2 => 6 * self::HOUR];

    private const UNREACHABLE_TRIES = 3;
    private const UNREACHABLE_AFTER = 3 * self::DAY;

    private bool $installed = false;

    public function __construct(private ConnectionRepository $connections)
    {
    }

    /** False until the migrations ran. */
    public function installed(): bool
    {
        return $this->installed = $this->installed || Schema::hasTable(self::TABLE);
    }

    public static function enabled(): bool
    {
        return (bool) self::setting('enabled', true);
    }

    public static function intervalDays(): int
    {
        $days = self::setting('interval_days', 7);

        return is_numeric($days) ? max(1, min(365, (int) $days)) : 7;
    }

    /**
     * Gives every connection that has none a time for its first automatic test, spread over the interval, and moves the
     * planned times after the interval was changed. Times of failing connections stay.
     */
    public function plan(): void
    {
        $now = Carbon::now()->getTimestamp();
        $days = self::intervalDays();
        $missing = DB::connection()->table('afina_connections')->whereIn('status', self::TESTED)
            ->whereNotIn('id', static fn (Builder $q) => $q->select('connection_id')->from(self::TABLE))->orderBy('id')->pluck('id');

        foreach ($missing as $id) {
            try {
                // Under the lock a delete takes, so no record is made for a connection that is gone.
                $this->connections->withLock((string) $id, function (Connection $current) use ($now, $days): void {
                    if (in_array($current->status(), self::TESTED, true)) {
                        $this->table()->insertOrIgnore(self::first($current->id(), $now + self::spread($days), $days) + self::told($this->connections->lastCheck($current->id())));
                    }
                });
            } catch (ConnectionException) {
                // Deleted meanwhile.
            }
        }

        foreach ($this->table()->where('interval_days', '!=', $days)->where('failures', 0)->whereNull('claim_token')->orderBy('connection_id')->get() as $row) {
            $next = $row->checked_ts === null ? 0 : (int) $row->checked_ts + $days * self::DAY;
            $next = max($next > $now ? $next : $now + self::spread($days), (int) $row->not_before_ts);
            $this->table()->where('connection_id', $row->connection_id)->where('next_ts', $row->next_ts)->whereNull('claim_token')
                ->update(['next_ts' => $next, 'interval_days' => $days]);
        }
    }

    public function dueCount(): int
    {
        return $this->due()->count();
    }

    /** @return list<object{connection_id: string, next_ts: int}> the longest due first */
    public function nextDue(int $limit): array
    {
        return $this->due()->orderBy('c.next_ts')->orderBy('c.connection_id')->limit($limit)->get(['c.connection_id', 'c.next_ts'])->all();
    }

    /**
     * Takes a due connection for one test. The planned time moves to the end of the claim, so a run that died is picked
     * up again then, and one connection on which runs die does not hold up the others.
     *
     * @return ?string the token to finish with; null when another run took it
     */
    public function claim(string $id, int $next): ?string
    {
        $token = (string) Str::uuid();

        return $this->table()->where('connection_id', $id)->where('next_ts', $next)
            ->update(['claim_token' => $token, 'next_ts' => Carbon::now()->getTimestamp() + self::LEASE]) === 1 ? $token : null;
    }

    /** Gives a claimed connection back untested: to the end of its rate limit, or an hour later. */
    public function release(string $token, ?int $until = null): void
    {
        $this->table()->where('claim_token', $token)->update(['claim_token' => null, 'next_ts' => $until ?? Carbon::now()->getTimestamp() + self::HOUR]);
    }

    /**
     * Keeps the outcome of an automatic test. Thrown away when the claim is not this run's any more (another run or a
     * test by hand came in), or the connection was deleted, moved to another status or given other settings or secrets meanwhile.
     * Only a success touches the connection itself, and only one in `error`: as after a test by hand.
     *
     * @param Connection $asked the connection as it was before the test
     * @param bool $refused whether the package reported the login as refused during the test
     * @param ?\DateTimeInterface $until end of a rate limit reported during the test: the next one is not before it
     * @return ?string the result kept, or null
     */
    public function finish(string $token, Connection $asked, ConnectionCheck $check, bool $refused, ?\DateTimeInterface $until = null): ?string
    {
        try {
            return $this->connections->withLock($asked->id(), function (Connection $current) use ($token, $asked, $check, $refused, $until): ?string {
                // Whatever becomes of the outcome, the service asked not to be called before that time.
                if ($until !== null) {
                    $this->hold($asked->id(), $until->getTimestamp() + 1);
                }

                $row = $this->table()->where('connection_id', $asked->id())->where('claim_token', $token)->first();

                if ($row === null) {
                    return null;
                }

                // Any move of the status is newer than the question; what the package itself sets during the test is never stored.
                if ($current->status() !== $asked->status() || $current->statusChangedAt() != $asked->statusChangedAt() || $current->configRevision() !== $asked->configRevision()
                    || $current->credentialsRevision() !== $asked->credentialsRevision()) {
                    // Not at once: a check that stores something in the settings each time would be asked without end.
                    $this->release($token, $until === null ? null : max(Carbon::now()->getTimestamp() + self::HOUR, $until->getTimestamp() + 1));

                    return null;
                }

                $result = self::result($check, $refused);
                // The read above takes no lock: another run may have taken the expired claim since.
                if (!$this->write($row, $current, $check->message, $result, self::AUTOMATIC, $token)) {
                    return null;
                }

                if ($result === self::OK && $current->status() === 'error') {
                    $this->connections->recordCheck($current->id(), $check->toArray()
                        + ['config_revision' => $current->configRevision(), 'credentials_revision' => $current->credentialsRevision()], $check->status);
                }

                return $result;
            });
        } catch (ConnectionException) {
            return null; // deleted meanwhile
        }
    }

    /**
     * Keeps the outcome of a test by hand, which the connection has already, and moves the next automatic one.
     *
     * @param array<string, mixed>|null $before the check stored before this one, which starts a record that is not there yet
     */
    public function byHand(Connection $asked, ConnectionCheck $check, ?array $before = null): void
    {
        if (!$this->installed()) {
            return;
        }

        try {
            $this->connections->withLock($asked->id(), function (Connection $current) use ($asked, $check, $before): void {
                if ($current->credentialsRevision() !== $asked->credentialsRevision()) {
                    return;
                }

                $this->table()->insertOrIgnore(self::first($asked->id(), Carbon::now()->getTimestamp(), self::intervalDays()) + self::told($before));
                $this->write($this->table()->where('connection_id', $asked->id())->first(), $asked, $check->message, self::result($check, false), self::HAND);
            });
        } catch (ConnectionException) {
            // Deleted meanwhile.
        }
    }

    /**
     * What is known of the tests of a connection; null until the migrations ran. Times are UTC.
     *
     * - `last`: the last test by either way; `last_ok_at`: when one last succeeded.
     * - `next.state`: `planned`, `running`, `due` (waits for the scheduler), `off` (switched off in the settings) or
     *   `status` (not tested in this status). `next.at` is the stored time a run goes by.
     * - `warning`: `unreachable` or `refused` once failures are enough to say so, else null.
     *
     * @return array<string, mixed>|null
     */
    public function view(Connection $connection): ?array
    {
        if (!$this->installed()) {
            return null;
        }

        $row = $this->row($connection->id());
        // A test from before this table existed, or one kept while it was missing.
        $told = self::told($this->connections->lastCheck($connection->id()));
        $last = $told !== [] && $told['checked_ts'] > (int) ($row->checked_ts ?? 0) ? (object) $told : $row;
        $worked = max((int) ($row->ok_ts ?? 0), (int) ($told['ok_ts'] ?? 0));
        $at = static fn (int $seconds): string => Timestamp::format(Carbon::createFromTimestampUTC($seconds));
        $next = $row === null ? null : (int) $row->next_ts;
        $state = match (true) {
            !self::enabled() => 'off',
            !in_array($connection->status(), self::TESTED, true) => 'status',
            $next === null, $next <= Carbon::now()->getTimestamp() => 'due',
            $row->claim_token !== null => 'running',
            default => 'planned',
        };

        return [
            'last' => $last?->checked_ts === null ? null : ['at' => $at((int) $last->checked_ts), 'by' => $last->checked_by, 'result' => $last->result,
                'message' => SecretMask::redact((string) $last->message, 500)],
            'last_ok_at' => $worked === 0 ? null : $at($worked),
            'next' => ['state' => $state, 'at' => $next === null || in_array($state, ['off', 'status'], true) ? null : $at($next)],
            'failed_tries' => (int) ($row->failures ?? 0),
            'warning' => $row === null || in_array($state, ['off', 'status'], true) ? null : self::warning($row, $connection, $at),
        ];
    }

    /**
     * An automatic success newer than the last test by hand, told as ConnectionRepository::lastCheck() tells one; else that
     * test, also a failed one. A test by hand that was not made never hides an earlier success of the same settings and secrets.
     * A failed automatic test is no evidence against a connection, only view() tells of it.
     *
     * @return array<string, mixed>|null
     */
    public function evidence(Connection $connection): ?array
    {
        $check = $this->connections->lastCheck($connection->id());
        $row = $this->installed() ? $this->row($connection->id()) : null;

        $notMade = (self::told($check)['result'] ?? null) === self::UNTESTABLE && $row !== null
            && (int) $row->ok_config_revision === $connection->configRevision() && (int) $row->ok_credentials_revision === $connection->credentialsRevision();

        if ($row?->ok_ts === null || (!$notMade && (int) $row->ok_ts <= (self::told($check)['checked_ts'] ?? 0))) {
            return $check;
        }

        return ['status' => 'active', 'checked' => true, 'checked_at' => Timestamp::format(Carbon::createFromTimestampUTC((int) $row->ok_ts)),
            'config_revision' => self::int($row->ok_config_revision), 'credentials_revision' => self::int($row->ok_credentials_revision)];
    }

    /** What tells whether stored answers about the connections are out of date. */
    public function state(): array
    {
        return $this->installed() ? [self::enabled(), $this->table()->orderBy('connection_id')->get(['connection_id', 'checked_ts', 'result', 'failures', 'refusals'])
            ->map(static fn (object $r) => [(string) $r->connection_id, (int) $r->checked_ts, (string) $r->result, (int) $r->failures, (int) $r->refusals])->all()] : [];
    }

    /** The one place that turns what a check showed into a stored result; no message is read for it. */
    private static function result(ConnectionCheck $check, bool $refused): string
    {
        $outcome = $check->outcome();

        return match (true) {
            $outcome === CheckOutcome::NotAsked => self::UNTESTABLE,
            // A check that fails all the same, e.g. for another account, is no success.
            $outcome === CheckOutcome::Accepted && in_array($check->status, ['active', 'degraded'], true) => self::OK,
            $refused, $outcome === CheckOutcome::Refused => self::REFUSED,
            $outcome === null => self::UNCLEAR,
            default => self::NO_ANSWER,
        };
    }

    /**
     * Keeps a rate limit that is not stored with the connection: no automatic test is planned before its end, whoever
     * plans it. A passed one holds nothing back, since every time planned is later than now.
     */
    private function hold(string $id, int $until): void
    {
        $this->table()->where('connection_id', $id)->where(static fn (Builder $q) => $q->whereNull('not_before_ts')->orWhere('not_before_ts', '<', $until))
            ->update(['not_before_ts' => $until]);
        // A claimed one gets its time when the claim ends.
        $this->table()->where('connection_id', $id)->whereNull('claim_token')->where('next_ts', '<', $until)->update(['next_ts' => $until]);
    }

    /** @param ?string $token the claim an automatic test must still hold; a test by hand ends any claim */
    private function write(object $row, Connection $about, string $message, string $result, string $by, ?string $token = null): bool
    {
        $now = Carbon::now()->getTimestamp();
        $days = self::intervalDays();
        $revisions = ['config_revision' => $about->configRevision(), 'credentials_revision' => $about->credentialsRevision()];
        $values = ['claim_token' => null, 'interval_days' => $days, 'checked_ts' => $now, 'checked_by' => $by, 'result' => $result,
            'message' => $message === '' ? null : $message] + $revisions;
        $streak = ['failures' => 0, 'first_failed_ts' => null, 'failed_ts' => null, 'refusals' => 0, 'refused_ts' => null];

        // Neither a success nor a failure.
        $nothing = $result === self::UNTESTABLE || $result === self::UNCLEAR;

        if ($nothing && (int) $row->failures > 0 && self::sameRevisions($row, $about)) {
            // Nothing was learned, so the failures before it still stand.
            $streak = [];
            $values['next_ts'] = $now + (self::PAUSES[(int) $row->failures] ?? self::DAY);
        } elseif ($result === self::OK || $nothing) {
            // A little early, so connections tested together do not stay together.
            $values['next_ts'] = $now + $days * self::DAY - random_int(0, intdiv($days * self::DAY, 10));

            if ($result === self::OK) {
                $values += ['ok_ts' => $now, 'ok_config_revision' => $about->configRevision(), 'ok_credentials_revision' => $about->credentialsRevision()];
            }
        } else {
            if (self::sameRevisions($row, $about)) {
                $streak = ['failures' => (int) $row->failures, 'first_failed_ts' => self::int($row->first_failed_ts), 'failed_ts' => self::int($row->failed_ts),
                    'refusals' => (int) $row->refusals, 'refused_ts' => self::int($row->refused_ts)];
            }

            $streak['first_failed_ts'] ??= $now;

            // Pressing the button again within the hour is the same try.
            if ($streak['failed_ts'] === null || $now - $streak['failed_ts'] >= self::HOUR) {
                $streak['failures']++;
                $streak['failed_ts'] = $now;
            }

            if ($result === self::REFUSED) {
                $streak['refused_ts'] ??= $now;
                $streak['refusals'] = $streak['refusals'] >= 2 || $now - $streak['refused_ts'] >= self::HOUR ? 2 : 1;
            }

            $values['next_ts'] = $now + (self::PAUSES[$streak['failures']] ?? self::DAY);
        }

        $values['next_ts'] = max($values['next_ts'], (int) $row->not_before_ts);
        $update = $this->table()->where('connection_id', $row->connection_id);

        if ($token !== null) {
            $update->where('claim_token', $token);
        }

        return $update->update($values + $streak) === 1;
    }

    /** @return array{code: string, since: string}|null */
    private static function warning(object $row, Connection $connection, \Closure $at): ?array
    {
        return match (true) {
            // About other settings or secrets than the present ones.
            (int) $row->failures === 0, !self::sameRevisions($row, $connection) => null,
            (int) $row->refusals >= 2 => ['code' => 'refused', 'since' => $at((int) $row->refused_ts)],
            (int) $row->failures >= self::UNREACHABLE_TRIES && (int) $row->failed_ts - (int) $row->first_failed_ts >= self::UNREACHABLE_AFTER
                => ['code' => 'unreachable', 'since' => $at((int) $row->first_failed_ts)],
            default => null,
        };
    }

    private static function sameRevisions(object $row, Connection $connection): bool
    {
        return (int) $row->config_revision === $connection->configRevision() && (int) $row->credentials_revision === $connection->credentialsRevision();
    }

    /**
     * The columns a check stored with the connection (ConnectionRepository::recordCheck()) tells.
     *
     * @param array<string, mixed>|null $check
     * @return array<string, mixed>
     */
    private static function told(?array $check): array
    {
        try {
            $at = is_string($check['checked_at'] ?? null) ? Carbon::parse($check['checked_at'])->getTimestamp() : null;
        } catch (\Throwable) {
            $at = null;
        }

        if ($at === null) {
            return [];
        }

        $status = in_array($check['status'] ?? null, ConnectionCheck::RESULTS, true) ? $check['status'] : 'error';
        $result = self::result(new ConnectionCheck($status, '', is_array($check['checks'] ?? null) ? $check['checks'] : [], ($check['checked'] ?? true) === true,
            is_string($check['outcome'] ?? null) ? CheckOutcome::tryFrom($check['outcome']) : null), false);
        $revisions = [self::int($check['config_revision'] ?? null), self::int($check['credentials_revision'] ?? null)];

        return ['checked_ts' => $at, 'checked_by' => self::HAND, 'result' => $result, 'message' => is_string($check['message'] ?? null) ? $check['message'] : null,
            'config_revision' => $revisions[0], 'credentials_revision' => $revisions[1]]
            + ($result === self::OK ? ['ok_ts' => $at, 'ok_config_revision' => $revisions[0], 'ok_credentials_revision' => $revisions[1]] : []);
    }

    /** @return array<string, mixed> */
    private static function first(string $id, int $next, int $days): array
    {
        return ['connection_id' => $id, 'next_ts' => $next, 'interval_days' => $days];
    }

    private static function spread(int $days): int
    {
        return random_int(60, $days * self::DAY);
    }

    private static function int(mixed $value): ?int
    {
        return is_numeric($value) ? (int) $value : null;
    }

    private static function setting(string $key, mixed $default): mixed
    {
        $app = Container::getInstance();

        return $app->bound('config') ? $app['config']->get("cms.settings.aFina.connection_checks.{$key}", $default) : $default;
    }

    private function row(string $id): ?object
    {
        return $this->table()->where('connection_id', $id)->first();
    }

    private function due(): Builder
    {
        return DB::connection()->table(self::TABLE . ' as c')->join('afina_connections as n', 'n.id', '=', 'c.connection_id')
            ->whereIn('n.status', self::TESTED)->where('c.next_ts', '<=', Carbon::now()->getTimestamp());
    }

    private function table(): Builder
    {
        return DB::connection()->table(self::TABLE);
    }
}
