<?php

namespace Elcreator\aFina\Admin;

use Elcreator\aFina\Profiles\ProfileApprover;
use Elcreator\aFina\Profiles\ProfileException;
use Elcreator\aFina\Profiles\SettingProfiles;
use Elcreator\aFina\Security\Permissions;
use Elcreator\aFina\Security\SecretMask;
use Elcreator\aFina\Settings\SettingKey;
use Illuminate\Contracts\Container\Container;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Who may do what with approved settings profiles. Drafting, cloning, withdrawing, activating and recording an
 * approval given elsewhere need `afina_manage`. An accountant approves in aFina with `afina_advice_answer`, only a
 * draft that names their own account, read from the signed-in manager and never from the arguments. Names of
 * approvers are shown on the manager pages only.
 */
final class ProfileAdmin
{
    public function __construct(private Container $app, private Access $access, private ?WriteGate $gate = null)
    {
    }

    /** @param array<string, mixed> $a connection (optional) */
    public function list(array $a): array
    {
        $this->manage(false);

        return ['profiles' => $this->guard(fn (SettingProfiles $p) => $p->list(self::text($a, 'connection', 36) ?: null, $this->personal()))];
    }

    /** For agents: the profiles, one version (`ref`), or the approvals that covered a `setting`. */
    public function read(array $a): array
    {
        return match (true) {
            isset($a['setting']) => $this->coverage($a),
            self::text($a, 'ref', 40) !== '' => (function () use ($a): array {
                $this->manage(false);

                return $this->version($a);
            })(),
            default => $this->list($a),
        };
    }

    /** One version with its flags and events; also for the accountant it names as reviewer. */
    public function version(array $a): array
    {
        $this->access->require(...($this->access->can(Permissions::MANAGE) ? [Permissions::MANAGE] : [Permissions::ADVICE_ANSWER]));
        $ref = self::text($a, 'ref', 40);
        $view = $this->guard(fn (SettingProfiles $p) => $p->version($ref, $this->personal()));

        if (!$this->access->can(Permissions::MANAGE) && !($this->access->can(Permissions::ADVICE_ANSWER) && $view['reviewer_user_id'] === $this->access->userId)) {
            throw AdminFailure::forbidden('Only a manager or the accountant named as reviewer reads this profile.');
        }

        return $view + ['events' => $this->guard(fn (SettingProfiles $p) => $p->events($ref))];
    }

    /**
     * @param array<string, mixed> $a connection, name, settings (list of {kind, id, environment, connection_id, places}), guidance,
     *        connectors, exclusions, effective_from, effective_until, time_zone, reviewer_user_id, profile (for its next version)
     */
    public function draft(array $a): array
    {
        $this->manage(true);
        $settings = $a['settings'] ?? null;

        if (!is_array($settings) || $settings === [] || count($settings) > 50) {
            throw AdminFailure::invalid('settings', 'settings is a list of 1 to 50 settings.');
        }

        $parsed = [];

        foreach ($settings as $s) {
            try {
                $parsed[] = ['key' => SettingKey::fromArray(is_array($s) ? $s : [])] + (is_array($s['places'] ?? null) ? ['places' => array_values($s['places'])] : []);
            } catch (\InvalidArgumentException $e) {
                throw AdminFailure::invalid('settings', $e->getMessage());
            }
        }

        if ((int) ($a['reviewer_user_id'] ?? 0) === $this->access->userId) {
            throw AdminFailure::invalid('reviewer_user_id', 'Name the accountant through their own manager account, not yours.');
        }

        $meta = array_intersect_key($a, array_flip(['guidance', 'connectors', 'exclusions', 'effective_from', 'effective_until', 'time_zone']))
            + (($a['reviewer_user_id'] ?? null) ? ['reviewer_user_id' => (int) $a['reviewer_user_id']] : []);

        foreach (['guidance', 'connectors', 'exclusions'] as $list) {
            if (isset($meta[$list]) && (!is_array($meta[$list]) || count($meta[$list]) > 50)) {
                throw AdminFailure::invalid($list, "{$list} is a list of at most 50.");
            }
        }

        foreach (['effective_from', 'effective_until', 'time_zone'] as $field) {
            $meta[$field] = self::text($a, $field, 64) ?: null;
        }

        $ref = $this->guard(fn (SettingProfiles $p) => $p->draft(self::text($a, 'connection', 36), self::text($a, 'name', 191), $parsed, $meta, $this->access->actorId(),
            self::text($a, 'profile', 24) ?: null));
        $this->log('draft', $ref, 'drafted');

        return ['ref' => $ref];
    }

    /** @param array<string, mixed> $a ref, target, values (by reviewed place) */
    public function fill(array $a): array
    {
        $this->manage(true);

        if (!is_array($a['values'] ?? null)) {
            throw AdminFailure::invalid('values', 'values holds the value of each reviewed place.');
        }

        $this->guard(fn (SettingProfiles $p) => $p->fill(self::text($a, 'ref', 40), self::text($a, 'target', 64), $a['values'], $this->access->actorId()));
        $this->log('fill', self::text($a, 'ref', 40), 'filled');

        return ['filled' => true];
    }

    /**
     * An accountant approves the draft naming them; a manager records an approval given elsewhere.
     *
     * @param array<string, mixed> $a ref, hash, approver (name), approved_on, evidence (recorded only)
     */
    public function approve(array $a): array
    {
        $this->gate?->check(false);
        $this->access->require(...($this->access->can(Permissions::MANAGE) ? [Permissions::MANAGE] : [Permissions::ADVICE_ANSWER]));
        $ref = self::text($a, 'ref', 40);
        $reviewer = $this->guard(fn (SettingProfiles $p) => $p->version($ref))['reviewer_user_id'];

        if ($this->access->can(Permissions::ADVICE_ANSWER) && $reviewer === $this->access->userId) {
            $approver = fn () => new ProfileApprover(ProfileApprover::ACCOUNTANT, self::text($a, 'approver', 191), self::text($a, 'approved_on', 10), $this->access->userId);
        } else {
            $this->access->require(Permissions::MANAGE);
            $approver = fn () => new ProfileApprover(ProfileApprover::OWNER, self::text($a, 'approver', 191), self::text($a, 'approved_on', 10), null,
                self::text($a, 'evidence', 500) ?: null);
        }

        $this->guard(fn (SettingProfiles $p) => $p->approve($ref, self::text($a, 'hash', 64), $approver(), $this->access->actorId()));
        $this->log('approve', $ref, 'approved');

        return ['approved' => true];
    }

    /** @param array<string, mixed> $a ref, reason */
    public function withdraw(array $a): array
    {
        $this->manage(true);
        $this->guard(fn (SettingProfiles $p) => $p->withdraw(self::text($a, 'ref', 40), $this->access->actorId(), self::text($a, 'reason', 500) ?: null));
        $this->log('withdraw', self::text($a, 'ref', 40), 'withdrawn');

        return ['withdrawn' => true];
    }

    /** @param array<string, mixed> $a ref, connection, name */
    public function clone(array $a): array
    {
        $this->manage(true);
        $ref = $this->guard(fn (SettingProfiles $p) => $p->clone(self::text($a, 'ref', 40), self::text($a, 'connection', 36), $this->access->actorId(), self::text($a, 'name', 191) ?: null));
        $this->log('clone', $ref, 'drafted');

        return ['ref' => $ref];
    }

    /** What activating would change at the connection, with the token to activate exactly this. */
    public function preview(array $a): array
    {
        $this->manage(false);

        return $this->guard(fn (SettingProfiles $p) => $p->preview(self::text($a, 'ref', 40)));
    }

    /** @param array<string, mixed> $a ref, token, reason */
    public function activate(array $a): array
    {
        $this->manage(true);
        $ref = self::text($a, 'ref', 40);

        try {
            $change = $this->guard(fn (SettingProfiles $p) => $p->activate($ref, self::text($a, 'token', 200), $this->access->actorId(), self::text($a, 'reason', 500) ?: null));
        } catch (AdminFailure $e) {
            $this->log('activate', $ref, 'refused');

            throw $e;
        }

        $this->log('activate', $ref, 'activated', $change);

        return ['activated' => true, 'change' => $change];
    }

    /** @param array<string, mixed> $a setting {kind, id, environment, connection_id}, at (ISO time), revision */
    public function coverage(array $a): array
    {
        $this->manage(false);

        try {
            $key = SettingKey::fromArray(is_array($a['setting'] ?? null) ? $a['setting'] : []);
            $at = self::text($a, 'at', 40) === '' ? null : new \DateTimeImmutable(self::text($a, 'at', 40));
        } catch (\Exception $e) {
            throw AdminFailure::invalid('setting', 'setting names a setting; at is a time such as 2027-01-31T10:00:00Z.');
        }

        return ['approvals' => $this->guard(fn (SettingProfiles $p) => $p->coverage($key, $at, isset($a['revision']) ? (int) $a['revision'] : null))];
    }

    private function personal(): bool
    {
        return $this->access->channel === Access::MANAGER;
    }

    private function manage(bool $writes): void
    {
        if ($writes) {
            $this->gate?->check(false);
        }

        $this->access->require(Permissions::MANAGE);
    }

    private function guard(callable $call): mixed
    {
        try {
            return $call($this->app->bound(SettingProfiles::class) ? $this->app->make(SettingProfiles::class) : new SettingProfiles($this->app));
        } catch (ProfileException $e) {
            $message = SecretMask::redact($e->getMessage(), 500);

            throw match ($e->reason) {
                ProfileException::NOT_FOUND => AdminFailure::notFound($message),
                ProfileException::STALE => AdminFailure::conflict($message, ['profile_error' => $e->reason]),
                ProfileException::STATE, ProfileException::NEEDS_REVIEW => new AdminFailure('refused', $message, 409, ['profile_error' => $e->reason]),
                default => AdminFailure::invalid('profile', $message),
            };
        }
    }

    /** One line per write, never a value or a name. */
    private function log(string $action, string $ref, string $outcome, ?int $change = null): void
    {
        try {
            $logger = $this->app->bound(LoggerInterface::class) ? $this->app->make(LoggerInterface::class) : new NullLogger();
        } catch (\Throwable) {
            $logger = new NullLogger();
        }

        $logger->info('aFina settings profile', ['actor' => $this->access->actorId(), 'action' => $action, 'profile' => $ref, 'change' => $change, 'outcome' => $outcome]);
    }

    private static function text(array $a, string $key, int $max): string
    {
        $value = is_scalar($a[$key] ?? null) ? trim((string) $a[$key]) : '';

        if (strlen($value) > $max) {
            throw AdminFailure::invalid($key, "{$key} is at most {$max} bytes.");
        }

        return $value;
    }
}
