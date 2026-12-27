<?php

namespace Elcreator\aFina\Profiles;

use Carbon\Carbon;
use Elcreator\aFina\Advice\DecisionEvidence;
use Elcreator\aFina\Connections\ConfigEquality;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Connections\ConnectionSources;
use Elcreator\aFina\Connectors\ConnectorRegistry;
use Elcreator\aFina\Guidance\GuidanceFreshness;
use Elcreator\aFina\Guidance\GuidanceLibrary;
use Elcreator\aFina\Security\SecretMask;
use Elcreator\aFina\Settings\EffectiveDate;
use Elcreator\aFina\Settings\Kinds\ConnectionSettingKind;
use Elcreator\aFina\Settings\Kinds\MappingSettingKind;
use Elcreator\aFina\Settings\SettingChanges;
use Elcreator\aFina\Settings\SettingClock;
use Elcreator\aFina\Settings\SettingException;
use Elcreator\aFina\Settings\SettingHistory;
use Elcreator\aFina\Settings\SettingKey;
use Elcreator\aFina\Settings\SettingKinds;
use Elcreator\aFina\Settings\SettingProposal;
use Elcreator\aFina\Settings\SettingRecorder;
use Elcreator\aFina\Settings\SettingRedactor;
use Elcreator\aFina\Settings\SettingRevision;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\ConnectionInterface as DbConnection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Settings a professional reviewed, saved under a name: a profile of one connection, in versions. A version holds the
 * reviewed places of each setting with their values (secrets masked), the guidance and connector versions it relies
 * on, what it does not cover and when it applies. Approving binds it to the setting versions that hold exactly these
 * values; a later change of a reviewed place, of the guidance, the connection's account or the connector flags it,
 * and the flag stays: only a newly approved version clears it. Activation writes the approved values through
 * {@see SettingChanges}; a clone to another connection is a draft.
 *
 * The caller checks permissions; these methods do not.
 */
final class SettingProfiles
{
    public const DRAFT = 'draft';
    public const APPROVED = 'approved';
    public const SUPERSEDED = 'superseded';
    public const WITHDRAWN = 'withdrawn';
    /** Read, never stored: an approved version whose last day has passed. */
    public const EXPIRED = 'expired';

    public const FLAG_SETTINGS = 'settings_changed';
    public const FLAG_GUIDANCE = 'guidance_changed';
    public const FLAG_GUIDANCE_MISSING = 'guidance_missing';
    public const FLAG_SCOPE = 'scope_changed';
    public const FLAG_CONNECTOR = 'connector_version';
    public const FLAG_UNREADABLE = 'setting_unreadable';

    /** Why a clone left a value for the reviewer to enter. */
    public const LEFT_ACCOUNT_ID = 'account_specific';
    public const LEFT_UNVERIFIED = 'unverified_id';

    private const MAX_ITEMS = 50;

    public function __construct(private Container $app)
    {
    }

    public function installed(): bool
    {
        try {
            return Schema::hasTable('afina_setting_profile_events') && $this->history()->installed();
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * A draft of the settings as they are now: a new profile, or the next version of $profile.
     *
     * @param list<array{key: SettingKey, places?: list<string>}> $settings of this connection or its environment;
     *        places are JSON pointers inside the value (`/mode`), '' the whole setting. A connection's own settings
     *        default to each field it has
     * @param array{guidance?: list<string>, connectors?: list<array{connector: string, versions: string}>, exclusions?: list<string>,
     *        effective_from?: ?string, effective_until?: ?string, time_zone?: ?string, reviewer_user_id?: ?int} $meta
     *        connectors default to the version of the connection's connector installed now
     * @return string the version reference, `<profile>@<version>`
     */
    public function draft(string $connectionId, string $name, array $settings, array $meta, string $actor, ?string $profile = null): string
    {
        $connection = $this->connection($connectionId);
        $items = [];

        if ($settings === [] || count($settings) > self::MAX_ITEMS) {
            throw new ProfileException(ProfileException::INVALID, 'A profile has 1 to ' . self::MAX_ITEMS . ' settings.');
        }

        foreach ($settings as $setting) {
            $key = $setting['key'];

            if ($key->environment !== $connection->environment() || ($key->connectionId !== '' && $key->connectionId !== $connection->id())) {
                throw new ProfileException(ProfileException::INVALID, 'A profile holds the settings of its own connection and of its environment only.');
            }

            if (isset($items[$key->hash])) {
                throw new ProfileException(ProfileException::INVALID, 'A setting is listed twice.');
            }

            $items[$key->hash] = $this->captured($key, $setting['places'] ?? null);
        }

        ksort($items);
        $meta = $this->meta($meta, $connection);
        $now = $this->now();

        return $this->db()->transaction(function (DbConnection $db) use ($connection, $name, $items, $meta, $actor, $profile, $now): string {
            if ($profile === null) {
                $profileId = $this->newProfile($db, $connection, $name, $actor, $now);
                $public = (string) $db->table('afina_setting_profiles')->where('id', $profileId)->value('public_id');
            } else {
                $row = $db->table('afina_setting_profiles')->where('public_id', $profile)->lockForUpdate()->first()
                    ?? throw new ProfileException(ProfileException::NOT_FOUND, 'No such profile.');

                if ((string) $row->connection_id !== $connection->id()) {
                    throw new ProfileException(ProfileException::INVALID, 'A new version is drafted for the connection of its profile.');
                }

                [$profileId, $public] = [(int) $row->id, $profile];
            }

            $number = $this->insertVersion($db, $profileId, array_values($items), $meta, $actor, $now);
            $this->event($db, $this->versionId($db, $profileId, $number), 'drafted', $actor);

            return $public . '@' . $number;
        });
    }

    /**
     * Enters the value of one setting of a draft, such as one a clone left for the reviewer.
     *
     * @param array<string, mixed> $values by reviewed place
     */
    public function fill(string $ref, string $target, array $values, string $actor): void
    {
        $this->db()->transaction(function (DbConnection $db) use ($ref, $target, $values, $actor): void {
            $row = $this->locked($db, $ref);
            $this->expect($row, [self::DRAFT]);
            $items = $this->decode($row->items);

            foreach ($items as &$item) {
                if ($item['target'] !== $target) {
                    continue;
                }

                $given = array_map('strval', array_keys($values));
                sort($given);

                if ($given !== $item['places']) {
                    throw new ProfileException(ProfileException::INVALID, 'Give a value for each reviewed place of the setting: ' . implode(', ', $item['places']) . '.');
                }

                $openText = $this->openText(SettingKey::fromArray($item['setting']));

                foreach ($values as $place => $value) {
                    $place = (string) $place;
                    // Redacted at its own place, so a secret name on the way to it counts and a place hidden before stays hidden.
                    $shown = SettingRedactor::redact(SettingRedactor::with(null, $place, $value), [], $item['hidden'], $openText);
                    $above = array_filter($shown->hidden, static fn (string $h) => $h !== $place && self::under($place, $h)) !== [];
                    $item['values'][$place] = $above ? SecretMask::MASK : (SettingRedactor::at($shown->value, $place)[0] ?? null);
                    $item['hidden'] = array_values(array_unique([...$item['hidden'], ...($above ? [$place] : $shown->hidden)]));
                }

                $item['left_out'] = null;
                $db->table('afina_setting_profile_versions')->where('id', $row->id)->update(['items' => json_encode($items, JSON_THROW_ON_ERROR),
                    'content_hash' => $this->contentHash($items, $row), 'updated_at' => SettingClock::write($this->now())]);
                $this->event($db, (int) $row->id, 'filled', $actor, null, ['target' => $target]);

                return;
            }

            throw new ProfileException(ProfileException::NOT_FOUND, 'The draft has no such setting.');
        });
    }

    /**
     * Approves a draft as the reviewer saw it ($hash of the view). Binds it to the setting versions that hold its values
     * now; a setting that holds others is approved but not in force until the version is activated. An earlier
     * approved version of the same profile is superseded.
     */
    public function approve(string $ref, string $hash, ProfileApprover $approver, string $actor): void
    {
        $row = $this->versionRow($ref);
        $this->expect($row, [self::DRAFT]);

        if (!hash_equals((string) $row->content_hash, $hash)) {
            throw new ProfileException(ProfileException::STALE, 'The draft changed after it was shown. Review it again.');
        }

        $items = $this->decode($row->items);

        foreach ($items as $item) {
            if ($item['left_out'] !== null) {
                throw new ProfileException(ProfileException::INVALID, "Enter the value of {$item['label']} first.");
            }
        }

        if ($approver->approvedOn > $this->now()->format('Y-m-d') || ($approver->source === ProfileApprover::ACCOUNTANT && ($actor !== 'manager:' . $approver->userId
            || ($row->reviewer_user_id !== null && (int) $row->reviewer_user_id !== $approver->userId)))) {
            throw new ProfileException(ProfileException::INVALID, 'An accountant approves with their own account a draft that names them, on a day that has begun.');
        }

        $profile = $this->profileRow((int) $row->profile_id);

        if (($scope = $this->scopeProblem($profile)) !== null) {
            throw new ProfileException(ProfileException::STATE, $scope);
        }

        foreach ($this->decode($row->guidance) as $guidance) {
            if ($this->guidance()->version($guidance) === null) {
                throw new ProfileException(ProfileException::INVALID, "No installed package has the guidance {$guidance}.");
            }
        }

        // Read before the transaction: recording a change found past aFina writes.
        $bound = [];

        foreach ($items as $item) {
            $latest = $this->current(SettingKey::fromArray($item['setting']));

            if ($latest !== null && self::holds($item, $latest)) {
                $bound[$item['target']] = $latest->revision;
            }
        }

        $now = $this->now();
        $evidence = $this->evidence();

        $this->db()->transaction(function (DbConnection $db) use ($row, $approver, $actor, $bound, $now, $hash, $ref, $profile, $evidence): void {
            $row = $this->locked($db, null, (int) $row->id);
            $this->expect($row, [self::DRAFT]);

            if (!hash_equals((string) $row->content_hash, $hash)) {
                throw new ProfileException(ProfileException::STALE, 'The draft changed after it was shown. Review it again.');
            }

            $stamp = SettingClock::write($now);

            $replaced = null;

            foreach ($db->table('afina_setting_profile_versions')->where('profile_id', $row->profile_id)->where('state', self::APPROVED)->lockForUpdate()->pluck('id') as $earlier) {
                $db->table('afina_setting_profile_versions')->where('id', $earlier)->update(['state' => self::SUPERSEDED, 'superseded_by' => $row->id,
                    'closed_by' => $actor, 'closed_at' => $stamp, 'updated_at' => $stamp]);
                $this->event($db, (int) $earlier, 'superseded', $actor, null, ['by' => (int) $row->version]);
                $replaced = $evidence->ofSource(DecisionEvidence::SOURCE_PROFILE, (string) $earlier, DecisionEvidence::CONFIRMATION) ?? $replaced;
            }

            $db->table('afina_setting_profile_versions')->where('id', $row->id)->update([
                'state' => self::APPROVED, 'approver_source' => $approver->source, 'approver_user_id' => $approver->userId,
                'approver_name' => mb_substr(SecretMask::redact(trim($approver->name), 191), 0, 191), 'approved_on' => $approver->approvedOn,
                'evidence' => $approver->evidence === null || trim($approver->evidence) === '' ? null : mb_substr(SecretMask::redact(trim($approver->evidence), 500), 0, 500),
                'approved_by' => $actor, 'approved_at' => $stamp, 'updated_at' => $stamp,
            ]);

            foreach ($bound as $target => $revision) {
                $db->table('afina_setting_profile_bindings')->insert(['version_id' => $row->id, 'target' => $target, 'revision' => $revision, 'origin' => 'approval', 'created_at' => $stamp]);
            }

            $this->event($db, (int) $row->id, 'approved', $actor, null, ['source' => $approver->source, 'bound' => count($bound)]);
            // An accountant approving in aFina signed in as the reviewer; an approval given elsewhere is the owner's record of it.
            $evidence->append($db, self::scopeOf($profile) + ['kind' => DecisionEvidence::CONFIRMATION,
                'outcome' => $approver->source === ProfileApprover::ACCOUNTANT ? 'approved' : 'recorded',
                'role' => $approver->source === ProfileApprover::ACCOUNTANT ? DecisionEvidence::ADVISER : DecisionEvidence::roleOf($actor), 'actor' => $actor,
                'subject' => $ref, 'guidance' => $this->decode($row->guidance) ?: null, 'shown_hash' => $hash, 'source_type' => DecisionEvidence::SOURCE_PROFILE,
                'source_id' => (string) $row->id, 'prior_id' => $replaced, 'relation' => $replaced === null ? null : DecisionEvidence::REPLACES],
                DecisionEvidence::SOURCE_PROFILE . ':' . $row->id . ':confirmation');
        });
    }

    /** Withdraws an approval, or discards a draft. The version stays, to explain what was done while it applied. */
    public function withdraw(string $ref, string $actor, ?string $reason = null): void
    {
        $this->db()->transaction(function (DbConnection $db) use ($ref, $actor, $reason): void {
            $row = $this->locked($db, $ref);
            $this->expect($row, [self::DRAFT, self::APPROVED]);
            $stamp = SettingClock::write($this->now());
            $reason = $reason === null || trim($reason) === '' ? null : mb_substr(SecretMask::redact(trim($reason), 500), 0, 500);
            $db->table('afina_setting_profile_versions')->where('id', $row->id)->update(['state' => self::WITHDRAWN, 'closed_by' => $actor, 'closed_reason' => $reason,
                'closed_at' => $stamp, 'updated_at' => $stamp]);
            $this->event($db, (int) $row->id, 'withdrawn', $actor, $reason, ['was' => (string) $row->state]);
            $approval = $row->state === self::APPROVED ? $this->evidence()->ofSource(DecisionEvidence::SOURCE_PROFILE, (string) $row->id, DecisionEvidence::CONFIRMATION) : null;

            if ($approval !== null) {
                $this->evidence()->append($db, self::scopeOf($this->profileRow((int) $row->profile_id)) + ['kind' => DecisionEvidence::CONFIRMATION,
                    'outcome' => DecisionEvidence::WITHDRAWN, 'role' => DecisionEvidence::roleOf($actor), 'actor' => $actor, 'subject' => $ref, 'reason' => $reason,
                    'source_type' => DecisionEvidence::SOURCE_PROFILE, 'source_id' => (string) $row->id, 'prior_id' => $approval, 'relation' => DecisionEvidence::WITHDRAWS],
                    DecisionEvidence::SOURCE_PROFILE . ':' . $row->id . ':withdrawn');
            }
        });
    }

    /**
     * A draft of a new profile for another connection of the same service, from any version. Secrets never travel:
     * hidden places stay masked and take the destination's own values on activation. For a connection of another
     * account, fields filled in after connecting are left out, and mapping values wait for the reviewer ({@see fill()}).
     *
     * @return string the reference of the draft
     */
    public function clone(string $ref, string $connectionId, string $actor, ?string $name = null): string
    {
        $row = $this->versionRow($ref);
        $profile = $this->profileRow((int) $row->profile_id);
        $destination = $this->connection($connectionId);

        if ($destination->provider() !== (string) $profile->provider) {
            throw new ProfileException(ProfileException::INVALID, 'A profile is cloned to a connection of the same service.');
        }

        $sameAccount = $destination->accountKey() === (string) $profile->account_key;
        $items = [];

        foreach ($this->decode($row->items) as $item) {
            $item = $this->moved($item, $destination, $sameAccount);
            $items[$item['target']] = $item;
        }

        ksort($items);
        $meta = ['guidance' => $this->decode($row->guidance), 'connectors' => $this->decode($row->connectors), 'exclusions' => $this->decode($row->exclusions),
            'effective_from' => $row->effective_from, 'effective_until' => $row->effective_until, 'time_zone' => $row->time_zone, 'reviewer_user_id' => null];
        $now = $this->now();

        return $this->db()->transaction(function (DbConnection $db) use ($destination, $name, $profile, $items, $meta, $actor, $row, $ref, $now): string {
            $profileId = $this->newProfile($db, $destination, $name ?? (string) $profile->name, $actor, $now);
            $number = $this->insertVersion($db, $profileId, array_values($items), $meta, $actor, $now, (int) $row->id);
            $this->event($db, $this->versionId($db, $profileId, $number), 'cloned', $actor, null, ['from' => $ref]);

            return $db->table('afina_setting_profiles')->where('id', $profileId)->value('public_id') . '@' . $number;
        });
    }

    /**
     * Records what changed since each approval: reviewed places, guidance, the connection's account or environment, the
     * connector. Run on reads and every minute by `afina:settings:activate`. A flag is never removed.
     *
     * @return int flags found now
     */
    public function check(?string $ref = null): int
    {
        if (!$this->installed()) {
            return 0;
        }

        return $this->refresh($ref === null ? $this->db()->table('afina_setting_profile_versions')->where('state', self::APPROVED)->orderBy('id')->get()->all()
            : [$this->versionRow($ref)]);
    }

    /**
     * @param list<object> $rows versions
     * @return int flags found now
     */
    private function refresh(array $rows): int
    {
        $found = 0;

        foreach ($rows as $row) {
            if ($row->state !== self::APPROVED) {
                continue;
            }

            try {
                $flags = $this->flagsNow($row);
            } catch (\Throwable) {
                // One version that cannot be checked keeps neither the others nor the reads from going on.
                continue;
            }

            foreach ($flags as [$reason, $subject, $detail]) {
                $found += $this->db()->transaction(function (DbConnection $db) use ($row, $reason, $subject, $detail): int {
                    $new = $db->table('afina_setting_profile_flags')->insertOrIgnore(['version_id' => $row->id, 'reason' => $reason, 'subject' => $subject,
                        'detail' => json_encode($detail, JSON_THROW_ON_ERROR), 'found_at' => SettingClock::write($this->now())]);

                    if ($new > 0) {
                        $this->event($db, (int) $row->id, 'flagged', 'afina', null, ['reason' => $reason]);
                    }

                    return $new;
                });
            }
        }

        return $found;
    }

    /**
     * What activating the version would change at its connection, and what stands in the way. Writes nothing but
     * the record of a change made past aFina.
     *
     * @return array{ref: string, applicable: bool, problems: list<array{code: string, message: string}>, settings: ?array<string, mixed>, token: string}
     */
    public function preview(string $ref): array
    {
        [$problems, $proposals, $token, $preview] = $this->activation($ref);

        return ['ref' => $ref, 'applicable' => $problems === [] && ($preview === null || $preview->applicable() || !$this->changesAnything($preview)),
            'problems' => $problems, 'settings' => $preview?->toArray(), 'token' => $token];
    }

    /**
     * Gives the connection the approved values, as previewed with $token, and binds the version to the setting versions
     * this made. A version whose values are in force already is only bound. An approval that was flagged, has ended or
     * does not apply yet is never activated.
     */
    public function activate(string $ref, string $token, string $actor, ?string $reason = null): ?int
    {
        [$problems, $proposals, $expected, $preview] = $this->activation($ref);

        if ($problems !== []) {
            throw new ProfileException($problems[0]['code'] === 'not_approved' ? ProfileException::STATE : ProfileException::NEEDS_REVIEW, $problems[0]['message']);
        }

        if (!hash_equals($expected, $token)) {
            throw new ProfileException(ProfileException::STALE, 'The settings or the profile changed after the preview. Preview again.');
        }

        $row = $this->versionRow($ref);
        $changeId = null;

        if ($preview !== null && $this->changesAnything($preview)) {
            // The change's token tells the check that this write is the activation, not a drift, should it look in between.
            $this->db()->transaction(fn (DbConnection $db) => $this->event($db, (int) $row->id, 'activating', $actor, null, ['token' => $token]));

            try {
                $changeId = $this->changes()->apply($proposals, $token, $actor, $reason)->id;
            } catch (SettingException $e) {
                throw new ProfileException($e->reason === SettingException::STALE ? ProfileException::STALE : ProfileException::INVALID, $e->getMessage(), $e);
            }
        }

        $now = SettingClock::write($this->now());
        $evidence = $this->evidence();
        $approval = $evidence->ofSource(DecisionEvidence::SOURCE_PROFILE, (string) $row->id, DecisionEvidence::CONFIRMATION);

        $this->db()->transaction(function (DbConnection $db) use ($row, $actor, $reason, $changeId, $now, $ref, $evidence, $approval): void {
            foreach ($this->decode($row->items) as $item) {
                $latest = $this->history()->latest(SettingKey::fromArray($item['setting']));

                if ($latest !== null && self::holds($item, $latest)) {
                    $db->table('afina_setting_profile_bindings')->insert(['version_id' => $row->id, 'target' => $item['target'], 'revision' => $latest->revision,
                        'origin' => 'activation', 'change_id' => $changeId, 'created_at' => $now]);
                }
            }

            $this->event($db, (int) $row->id, 'activated', $actor, $reason === null || trim($reason) === '' ? null : mb_substr(SecretMask::redact(trim($reason), 500), 0, 500),
                ['change_id' => $changeId]);
            $count = !$evidence->installed() ? 0 : $db->table(DecisionEvidence::TABLE)->where('source_type', DecisionEvidence::SOURCE_PROFILE)->where('source_id', (string) $row->id)
                ->where('kind', DecisionEvidence::ACTIVATION)->count();
            $evidence->append($db, self::scopeOf($this->profileRow((int) $row->profile_id)) + ['kind' => DecisionEvidence::ACTIVATION,
                'outcome' => $changeId === null ? 'bound' : 'applied', 'role' => DecisionEvidence::roleOf($actor), 'actor' => $actor, 'subject' => $ref, 'reason' => $reason,
                'change_id' => $changeId, 'basis_id' => $approval, 'source_type' => DecisionEvidence::SOURCE_PROFILE, 'source_id' => (string) $row->id],
                DecisionEvidence::SOURCE_PROFILE . ':' . $row->id . ':activation:' . $count);
        });

        return $changeId;
    }

    /**
     * One version as it reads now, with its state, flags and which settings hold its values.
     *
     * @param bool $personal with the approver's name and evidence: manager pages only
     * @return array<string, mixed>
     */
    public function version(string $ref, bool $personal = false): array
    {
        $this->check($ref);

        return $this->view($this->versionRow($ref), $personal);
    }

    /** @return list<array<string, mixed>> the profiles, newest first, each with its versions */
    public function list(?string $connectionId = null, bool $personal = false): array
    {
        $this->check();
        $query = $this->db()->table('afina_setting_profiles')->orderByDesc('id')->limit(200);

        if ($connectionId !== null) {
            $query->where('connection_id', $connectionId);
        }

        return array_map(fn (object $p) => [
            'id' => (string) $p->public_id, 'name' => (string) $p->name, 'connection_id' => (string) $p->connection_id, 'provider' => (string) $p->provider,
            'environment' => (string) $p->environment,
            'versions' => array_map(fn (object $v) => $this->view($v, $personal),
                $this->db()->table('afina_setting_profile_versions')->where('profile_id', $p->id)->orderByDesc('version')->get()->all()),
        ], $query->get()->all());
    }

    /** @return list<array{event: string, actor: string, reason: ?string, data: array<string, mixed>, at: string}> */
    public function events(string $ref): array
    {
        $row = $this->versionRow($ref);

        return array_map(static fn (object $e) => ['event' => (string) $e->event, 'actor' => (string) $e->actor, 'reason' => $e->reason,
            'data' => $e->data === null ? [] : json_decode((string) $e->data, true, 32, JSON_THROW_ON_ERROR), 'at' => SettingClock::read((string) $e->created_at)->format('Y-m-d\TH:i:s.v\Z')],
            $this->db()->table('afina_setting_profile_events')->where('version_id', $row->id)->orderBy('id')->get()->all());
    }

    /**
     * Which approvals covered a setting at a time: approved by then, not yet withdrawn or superseded, inside their
     * period, with no other finding by then, and bound to a version of the setting that no change of a reviewed place
     * had followed. Also withdrawn
     * and superseded ones, to explain earlier transactions.
     *
     * @param ?int $revision the version a transaction used ({@see \Elcreator\aFina\Settings\SettingUses::of()}); null:
     *        the one in force at $at
     * @return list<array<string, mixed>>
     */
    public function coverage(SettingKey $key, ?\DateTimeInterface $at = null, ?int $revision = null): array
    {
        $at = \DateTimeImmutable::createFromInterface($at ?? $this->now())->setTimezone(new \DateTimeZone('UTC'));
        $revision ??= $this->history()->at($key, $at)?->revision;

        if ($revision === null) {
            return [];
        }

        // Findings since the last scheduled check count now, as on every other read.
        $this->refresh($this->db()->table('afina_setting_profile_versions')->where('state', self::APPROVED)
            ->whereIn('id', $this->db()->table('afina_setting_profile_bindings')->where('target', $key->hash)->select('version_id'))->orderBy('id')->get()->all());
        $out = [];
        $rows = $this->db()->table('afina_setting_profile_bindings as b')->join('afina_setting_profile_versions as v', 'v.id', '=', 'b.version_id')
            ->where('b.target', $key->hash)->where('b.revision', '<=', $revision)->whereNotNull('v.approved_at')
            ->orderBy('b.id')->get(['v.*', 'b.revision as bound_revision', 'b.created_at as bound_at'])->all();
        $seen = [];

        foreach (array_reverse($rows) as $row) {
            if (isset($seen[$row->id]) || SettingClock::read((string) $row->approved_at) > $at || SettingClock::read((string) $row->bound_at) > $at
                || ($row->closed_at !== null && SettingClock::read((string) $row->closed_at) <= $at) || !$this->inPeriod($row, $at)) {
                continue;
            }

            $seen[$row->id] = true;
            $item = $this->itemOf($row, $key->hash);
            // A change of this setting counts from the version that made it (the drift below); any other finding from when it was found.
            if ($this->flaggedBy($row, $key, $at)) {
                continue;
            }

            if ($item === null || $this->drift($item, (int) $row->bound_revision, $revision, []) !== null) {
                continue;
            }

            $profile = $this->profileRow((int) $row->profile_id);
            $out[] = ['ref' => $profile->public_id . '@' . $row->version, 'name' => (string) $profile->name, 'state' => $this->state($row),
                'approver' => ['source' => (string) $row->approver_source, 'approved_on' => (string) $row->approved_on],
                'approved_at' => SettingClock::read((string) $row->approved_at)->format('Y-m-d\TH:i:s.v\Z'), 'bound_revision' => (int) $row->bound_revision];
        }

        return $out;
    }

    /** Whether a finding other than a change of $key itself counted against the version by $at. */
    private function flaggedBy(object $row, SettingKey $key, \DateTimeImmutable $at): bool
    {
        $flags = $this->db()->table('afina_setting_profile_flags')->where('version_id', $row->id)
            ->where(static fn ($q) => $q->where('reason', '!=', self::FLAG_SETTINGS)->orWhere('subject', '!=', $key->hash))->get()->all();

        foreach ($flags as $flag) {
            $from = SettingClock::read((string) $flag->found_at);

            // A change of another reviewed setting counts from the change, not from when it was found.
            if ($flag->reason === self::FLAG_SETTINGS) {
                $when = $this->db()->table('afina_setting_revisions')->where('target', (string) $flag->subject)
                    ->where('revision', (int) (json_decode((string) $flag->detail, true)['revision'] ?? 0))->value('in_force_at');
                $from = $when === null ? $from : min($from, SettingClock::read((string) $when));
            }

            if ($from <= $at) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, mixed> */
    private function view(object $row, bool $personal): array
    {
        $profile = $this->profileRow((int) $row->profile_id);
        $bindings = $this->bindings((int) $row->id);
        $flags = $this->db()->table('afina_setting_profile_flags')->where('version_id', $row->id)->orderBy('id')->get()->all();
        $state = $this->state($row);

        return [
            'ref' => $profile->public_id . '@' . $row->version, 'profile' => (string) $profile->public_id, 'name' => (string) $profile->name, 'version' => (int) $row->version,
            'connection_id' => (string) $profile->connection_id, 'environment' => (string) $profile->environment, 'state' => $state,
            'in_effect' => $state === self::APPROVED && $this->inPeriod($row, $this->now()),
            'needs_review' => $flags !== [], 'hash' => (string) $row->content_hash,
            'flags' => array_map(static fn (object $f) => ['reason' => (string) $f->reason, 'subject' => (string) $f->subject,
                'detail' => json_decode((string) $f->detail, true, 32, JSON_THROW_ON_ERROR), 'found_at' => SettingClock::read((string) $f->found_at)->format('Y-m-d\TH:i:s.v\Z')], $flags),
            'items' => array_map(static fn (array $i) => ['setting' => $i['setting'], 'target' => $i['target'], 'label' => $i['label'], 'places' => $i['places'],
                'values' => $i['values'], 'hidden' => $i['hidden'], 'left_out' => $i['left_out'], 'bound_revision' => $bindings[$i['target']] ?? null], $this->decode($row->items)),
            'guidance' => $this->decode($row->guidance), 'connectors' => $this->decode($row->connectors), 'exclusions' => $this->decode($row->exclusions),
            'effective' => ['from' => $row->effective_from, 'until' => $row->effective_until, 'time_zone' => $row->time_zone],
            'reviewer_user_id' => $row->reviewer_user_id === null ? null : (int) $row->reviewer_user_id,
            'approver' => $row->approver_source === null ? null : ['source' => (string) $row->approver_source, 'approved_on' => (string) $row->approved_on,
                'user_id' => $row->approver_user_id === null ? null : (int) $row->approver_user_id]
                + ($personal ? ['name' => (string) $row->approver_name, 'evidence' => $row->evidence] : []),
            'approved_at' => $row->approved_at === null ? null : SettingClock::read((string) $row->approved_at)->format('Y-m-d\TH:i:s.v\Z'),
            'cloned_from' => $row->cloned_from === null ? null : $this->refOf((int) $row->cloned_from),
            'closed' => $row->closed_at === null ? null : ['by' => (string) $row->closed_by, 'reason' => $row->closed_reason,
                'at' => SettingClock::read((string) $row->closed_at)->format('Y-m-d\TH:i:s.v\Z')],
        ];
    }

    /** @return list<array{0: string, 1: string, 2: array<string, mixed>}> reason, subject, detail */
    private function flagsNow(object $row): array
    {
        $out = [];
        $profile = $this->profileRow((int) $row->profile_id);

        if (($scope = $this->scopeProblem($profile)) !== null) {
            $out[] = [self::FLAG_SCOPE, 'connection', ['message' => $scope]];
        }

        $bindings = $this->bindings((int) $row->id);
        $activations = $this->activationTokens((int) $row->id);

        foreach ($this->decode($row->items) as $item) {
            if (!isset($bindings[$item['target']])) {
                continue;
            }

            try {
                $this->current(SettingKey::fromArray($item['setting']));
            } catch (ProfileException) {
                $out[] = [self::FLAG_UNREADABLE, $item['target'], ['label' => $item['label']]];
                continue;
            }

            if (($drift = $this->drift($item, $bindings[$item['target']], null, $activations)) !== null) {
                $out[] = [self::FLAG_SETTINGS, $item['target'], ['label' => $item['label'], 'revision' => $drift->revision, 'change_id' => $drift->changeId]];
            }
        }

        foreach ($this->decode($row->guidance) as $ref) {
            $record = $this->guidance()->version($ref);

            if ($record === null) {
                $out[] = [self::FLAG_GUIDANCE_MISSING, $ref, []];
            } elseif (($why = array_values(array_intersect(array_map(static fn (GuidanceFreshness $f) => $f->value, $this->guidance()->freshness($record)),
                [GuidanceFreshness::WITHDRAWN->value, GuidanceFreshness::SUPERSEDED->value]))) !== []) {
                $out[] = [self::FLAG_GUIDANCE, $ref, ['freshness' => $why]];
            }
        }

        foreach ($this->decode($row->connectors) as $connector) {
            $installed = $this->installedVersion((string) $connector['connector']);

            if ($installed === null || !self::matches($installed, (string) $connector['versions'])) {
                $out[] = [self::FLAG_CONNECTOR, (string) $connector['connector'], ['installed' => $installed, 'versions' => (string) $connector['versions']]];
            }
        }

        return $out;
    }

    /**
     * The first version after $bound up to $upTo that changed a reviewed place, other than by activating this profile.
     *
     * @param array<string, mixed> $item
     * @param list<string> $activations tokens of this version's activations
     */
    private function drift(array $item, int $bound, ?int $upTo, array $activations): ?SettingRevision
    {
        $query = $this->db()->table('afina_setting_revisions')->where('target', $item['target'])->where('revision', '>', $bound)->orderBy('revision');

        if ($upTo !== null) {
            $query->where('revision', '<=', $upTo);
        }

        foreach ($query->get()->all() as $row) {
            $diff = $row->diff === null ? null : json_decode((string) $row->diff, true, SettingRedactor::DEPTH, JSON_THROW_ON_ERROR);
            $touched = $diff === null;

            foreach ($diff ?? [] as $place) {
                if (!($place['hidden'] ?? false) && array_filter($item['places'], static fn (string $p) => self::overlaps($p, (string) $place['path'])) !== []) {
                    $touched = true;
                }
            }

            if (!$touched) {
                continue;
            }

            $token = $activations === [] ? null : $this->db()->table('afina_setting_changes')->where('id', $row->change_id)->value('token');

            if ($token !== null && in_array($token, $activations, true) && self::holds($item, SettingRevision::fromRow($row))) {
                continue;
            }

            return SettingRevision::fromRow($row);
        }

        return null;
    }

    /** @return array{0: list<array{code: string, message: string}>, 1: list<SettingProposal>, 2: string, 3: ?\Elcreator\aFina\Settings\SettingPreview} */
    private function activation(string $ref): array
    {
        $this->check($ref);
        $row = $this->versionRow($ref);
        $state = $this->state($row);
        $problems = [];
        $add = static function (string $code, string $message) use (&$problems): void {
            $problems[] = ['code' => $code, 'message' => $message];
        };

        if ($state !== self::APPROVED) {
            $add($state === self::EXPIRED ? 'expired' : 'not_approved', $state === self::EXPIRED ? 'The approval has ended.' : 'Only an approved version is activated.');
        } elseif (!$this->inPeriod($row, $this->now())) {
            $add('not_in_effect', 'The approval does not apply yet.');
        }

        if ($this->db()->table('afina_setting_profile_flags')->where('version_id', $row->id)->exists()) {
            $add('needs_review', 'Something the approval relies on changed since. Have a new version approved.');
        }

        $proposals = [];
        $revisions = [];

        foreach ($this->decode($row->items) as $item) {
            $key = SettingKey::fromArray($item['setting']);

            if ($item['left_out'] !== null) {
                $add('needs_value', "Enter the value of {$item['label']} first.");
                continue;
            }

            try {
                $current = $this->kinds()->get($key->kind)->read($key);
                $value = self::applied($item, $current->value);
            } catch (SettingException $e) {
                $add($e->reason === SettingException::HIDDEN ? 'hidden_value' : 'invalid', "{$item['label']}: {$e->getMessage()}");
                continue;
            }

            $revisions[] = [$item['target'], $this->history()->latest($key)?->revision];

            if (!ConfigEquality::same($value, $current->value)) {
                $proposals[] = new SettingProposal($key, $value);
            }
        }

        $preview = null;
        $token = 'bind:' . hash('sha256', json_encode([$ref, $row->content_hash, $revisions], JSON_THROW_ON_ERROR));

        if ($proposals !== [] && $problems === []) {
            try {
                $preview = $this->changes()->preview($proposals);
                $token = $preview->token;
            } catch (SettingException $e) {
                $add('invalid', $e->getMessage());
            }

            foreach ($preview?->items ?? [] as $item) {
                if ($item->problem !== null) {
                    $add($item->problem->reason === SettingException::MANAGED ? 'managed_elsewhere' : 'invalid', "{$item->current->label}: {$item->problem->getMessage()}");
                }
            }
        }

        return [$problems, $proposals, $token, $preview];
    }

    private function changesAnything(\Elcreator\aFina\Settings\SettingPreview $preview): bool
    {
        foreach ($preview->items as $item) {
            if ($item->changes()) {
                return true;
            }
        }

        return false;
    }

    /**
     * The value to store: the current one with the reviewed places replaced, the masked places filled in from the
     * current value. A mask that cannot be filled is refused, never stored.
     *
     * @param array<string, mixed> $item
     */
    private static function applied(array $item, mixed $current): mixed
    {
        $value = $current;

        foreach ($item['places'] as $place) {
            $value = SettingRedactor::with($value, $place, $item['values'][$place] ?? null);
        }

        return SettingRedactor::restore($value, $current, $item['hidden']);
    }

    /**
     * An item captured from the setting's latest version.
     *
     * @param ?list<string> $places
     * @return array<string, mixed>
     */
    private function captured(SettingKey $key, ?array $places): array
    {
        $latest = $this->current($key) ?? throw new ProfileException(ProfileException::INVALID, 'A setting of the profile has no value yet.');

        if ($places === null) {
            $places = $key->kind === ConnectionSettingKind::KIND && is_array($latest->value)
                ? array_values(array_filter(array_map(static fn ($field) => '/' . self::escape((string) $field), array_keys($latest->value)),
                    static fn (string $p) => !in_array($p, $latest->hidden, true)))
                : [''];
        }

        foreach ($places as $place) {
            if (!is_string($place) || ($place !== '' && !str_starts_with($place, '/')) || strlen($place) > 500) {
                throw new ProfileException(ProfileException::INVALID, 'A reviewed place is a JSON pointer such as /mode, or empty for the whole setting.');
            }
        }

        $places = array_values(array_unique($places));
        sort($places);

        if ($places === []) {
            throw new ProfileException(ProfileException::INVALID, 'Name at least one reviewed place of each setting.');
        }

        $values = [];

        foreach ($places as $place) {
            $values[$place] = SettingRedactor::at($latest->value, $place)[0] ?? null;
        }

        return ['setting' => $key->toArray(), 'target' => $key->hash, 'label' => $latest->label, 'places' => $places, 'values' => $values,
            'hidden' => array_values(array_filter($latest->hidden, static fn (string $h) => array_filter($places, static fn (string $p) => self::under($h, $p)) !== [])),
            'left_out' => null];
    }

    /**
     * An item for another connection: re-keyed by its kind, without what belongs to the source account.
     *
     * @param array<string, mixed> $item
     * @return array<string, mixed>
     */
    private function moved(array $item, Connection $destination, bool $sameAccount): array
    {
        $key = SettingKey::fromArray($item['setting']);

        $new = match (true) {
            $key->connectionId === '' => new SettingKey($key->kind, $key->id, $destination->environment()),
            $key->kind === ConnectionSettingKind::KIND => ConnectionSettingKind::key($destination),
            $key->kind === MappingSettingKind::KIND => (static function () use ($key, $destination): SettingKey {
                $q = MappingSettingKind::query($key);

                return MappingSettingKind::key($q->domain, $q->sourceKey, $destination->id(), $destination->environment(), $q->source);
            })(),
            default => new SettingKey($key->kind, $key->id, $destination->environment(), $destination->id()),
        };

        $item['setting'] = $new->toArray();
        $item['target'] = $new->hash;

        if ($sameAccount) {
            return $item;
        }

        if ($new->kind === ConnectionSettingKind::KIND) {
            // Ids the package filled in after connecting belong to the source account: they stay out, not even as a draft.
            $bound = $this->boundFields($destination->provider());

            if ($item['places'] === [''] && is_array($item['values'][''])) {
                $whole = $item['values'][''];
                $item['places'] = array_map(static fn ($f) => '/' . self::escape((string) $f), array_keys($whole));
                $item['values'] = array_combine($item['places'], array_values($whole));
                sort($item['places']);
            }

            foreach ($item['places'] as $i => $place) {
                if (in_array(explode('/', $place)[1] ?? '', $bound, true)) {
                    unset($item['places'][$i], $item['values'][$place]);
                    $item['hidden'] = array_values(array_filter($item['hidden'], static fn (string $h) => !self::under($h, $place)));
                }
            }

            $item['places'] = array_values($item['places']);

            if ($item['places'] === []) {
                throw new ProfileException(ProfileException::INVALID, "{$item['label']} has only values of the source account.");
            }
        } elseif ($new->kind === MappingSettingKind::KIND) {
            // A connector's check passes a domain it does not check, so no answer proves an id exists in the other account.
            $item['values'] = array_fill_keys($item['places'], null);
            $item['hidden'] = [];
            $item['left_out'] = self::LEFT_UNVERIFIED;
        }

        return $item;
    }

    /** @return list<string> top-level fields of a connection that the package fills in after connecting */
    private function boundFields(string $provider): array
    {
        try {
            $schema = $this->app->make(ConnectionSources::class)->schema($provider);
        } catch (\Throwable) {
            $schema = null;
        }

        if ($schema === null) {
            throw new ProfileException(ProfileException::INVALID, 'The fields of the service are not known, so the values of the source account cannot be left out. Install its package first.');
        }

        return array_values(array_map(static fn ($f) => $f->key,
            array_filter($schema->publicFields(), static fn ($f) => $f->boundAfterConnect || $f->choicesAfterConnect)));
    }

    /**
     * Whether the reviewed places of a setting version hold the item's values, as far as anybody can see: masked
     * places are no part of a review.
     *
     * @param array<string, mixed> $item
     */
    private static function holds(array $item, SettingRevision $revision): bool
    {
        foreach ($item['places'] as $place) {
            $now = SettingRedactor::at($revision->value, $place)[0] ?? null;
            $approved = $item['values'][$place] ?? null;

            foreach ([...$item['hidden'], ...$revision->hidden] as $hidden) {
                if ($hidden === $place) {
                    continue 2;
                }

                if (self::under($hidden, $place)) {
                    $inner = substr($hidden, strlen($place));
                    $now = SettingRedactor::at($now, $inner) === null ? $now : SettingRedactor::with($now, $inner, SecretMask::MASK);
                    $approved = SettingRedactor::at($approved, $inner) === null ? $approved : SettingRedactor::with($approved, $inner, SecretMask::MASK);
                }
            }

            if (!ConfigEquality::same($now, $approved)) {
                return false;
            }
        }

        return true;
    }

    /** As in {@see \Elcreator\aFina\Settings\SettingState}; 0 for a setting that cannot be read. */
    private function openText(SettingKey $key): int
    {
        try {
            return $this->kinds()->get($key->kind)->read($key)->openText;
        } catch (SettingException) {
            return 0;
        }
    }

    /** The latest version of a setting, after recording a change made past aFina. */
    private function current(SettingKey $key): ?SettingRevision
    {
        try {
            $state = $this->kinds()->get($key->kind)->read($key);
        } catch (SettingException $e) {
            throw new ProfileException(ProfileException::INVALID, $e->getMessage(), $e);
        }

        return $this->recorder()->observe($key, $state) ?? $this->history()->latest($key);
    }

    /** Why the connection of a profile is no longer the business it was made for; null while it is. */
    private function scopeProblem(object $profile): ?string
    {
        try {
            $connection = $this->app->make(ConnectionRepository::class)->get((string) $profile->connection_id);
        } catch (\Throwable) {
            return 'The connection was removed.';
        }

        return match (true) {
            $connection->environment() !== (string) $profile->environment => 'The connection moved to another environment.',
            $connection->accountKeyProvisional() || $connection->accountKey() !== (string) $profile->account_key => 'The connection uses another account.',
            default => null,
        };
    }

    private function connection(string $id): Connection
    {
        try {
            $connection = $this->app->make(ConnectionRepository::class)->get($id);
        } catch (\Throwable) {
            throw new ProfileException(ProfileException::NOT_FOUND, 'No such connection.');
        }

        if ($connection->accountKeyProvisional()) {
            throw new ProfileException(ProfileException::INVALID, 'Confirm which account the connection uses first.');
        }

        return $connection;
    }

    /**
     * @param array<string, mixed> $meta
     * @return array<string, mixed>
     */
    private function meta(array $meta, Connection $connection): array
    {
        foreach (['guidance', 'connectors', 'exclusions'] as $list) {
            if (!is_array($meta[$list] ?? []) || count($meta[$list] ?? []) > 50) {
                throw new ProfileException(ProfileException::INVALID, "{$list} is a list of at most 50.");
            }
        }

        $guidance = array_values(array_unique(array_map('strval', $meta['guidance'] ?? [])));

        foreach ($guidance as $ref) {
            if ($this->guidance()->version($ref) === null) {
                throw new ProfileException(ProfileException::INVALID, "No installed package has the guidance {$ref}.");
            }
        }

        $connectors = $meta['connectors'] ?? null;

        if ($connectors === null) {
            $installed = $this->installedVersion($connection->provider());
            $connectors = $installed === null ? [] : [['connector' => $connection->provider(), 'versions' => $installed]];
        }

        foreach ($connectors as $c) {
            if (!is_array($c) || preg_match('/^[a-z][a-z0-9_]{0,63}$/D', (string) ($c['connector'] ?? '')) !== 1 || trim((string) ($c['versions'] ?? '')) === ''
                || strlen((string) $c['versions']) > 191) {
                throw new ProfileException(ProfileException::INVALID, 'A connector version names the connector and its versions, such as 0.1.* or 0.1.4, 0.1.5.');
            }
        }

        $exclusions = array_values(array_filter(array_map(static fn ($e) => mb_substr(SecretMask::redact(trim((string) $e), 500), 0, 500), $meta['exclusions'] ?? []), static fn ($e) => $e !== ''));
        [$from, $until, $zone] = [$meta['effective_from'] ?? null, $meta['effective_until'] ?? null, $meta['time_zone'] ?? null];

        try {
            $starts = $from === null ? null : EffectiveDate::on((string) $from, (string) $zone);
            $ends = $until === null ? null : EffectiveDate::on((string) $until, (string) $zone);
        } catch (SettingException $e) {
            throw new ProfileException(ProfileException::INVALID, $e->getMessage() . ' A period needs a time zone too.', $e);
        }

        if ($starts !== null && $ends !== null && $ends->at < $starts->at) {
            throw new ProfileException(ProfileException::INVALID, 'The period ends before it starts.');
        }

        return ['guidance' => $guidance, 'connectors' => array_map(static fn (array $c) => ['connector' => (string) $c['connector'], 'versions' => trim((string) $c['versions'])], array_values($connectors)),
            'exclusions' => $exclusions, 'effective_from' => $from, 'effective_until' => $until, 'time_zone' => $from === null && $until === null ? null : $zone,
            'reviewer_user_id' => isset($meta['reviewer_user_id']) ? (int) $meta['reviewer_user_id'] : null];
    }

    /** Whether a version is inside one of the listed ones: `0.1.4`, `0.1.*`, several separated by commas. */
    private static function matches(string $installed, string $versions): bool
    {
        foreach (array_map('trim', explode(',', $versions)) as $pattern) {
            if ($pattern === $installed || (str_ends_with($pattern, '*') && str_starts_with($installed, substr($pattern, 0, -1)))) {
                return true;
            }
        }

        return false;
    }

    private function installedVersion(string $connector): ?string
    {
        return $this->registry()->has($connector) ? ltrim($this->registry()->get($connector)->version, 'v') : null;
    }

    private function inPeriod(object $row, \DateTimeInterface $at): bool
    {
        if ($row->effective_from !== null && EffectiveDate::on((string) $row->effective_from, (string) $row->time_zone)->at > $at) {
            return false;
        }

        return $row->effective_until === null || $at < self::dayAfter((string) $row->effective_until, (string) $row->time_zone);
    }

    private static function dayAfter(string $date, string $zone): \DateTimeImmutable
    {
        return EffectiveDate::on((new \DateTimeImmutable($date))->modify('+1 day')->format('Y-m-d'), $zone)->at;
    }

    private function state(object $row): string
    {
        return $row->state === self::APPROVED && $row->effective_until !== null && $this->now() >= self::dayAfter((string) $row->effective_until, (string) $row->time_zone)
            ? self::EXPIRED : (string) $row->state;
    }

    /** @return array<string, int> the revision each setting is bound to now, by target */
    private function bindings(int $versionId): array
    {
        $out = [];

        foreach ($this->db()->table('afina_setting_profile_bindings')->where('version_id', $versionId)->orderBy('id')->get(['target', 'revision']) as $b) {
            $out[(string) $b->target] = (int) $b->revision;
        }

        return $out;
    }

    /** @return list<string> */
    private function activationTokens(int $versionId): array
    {
        return array_values(array_filter(array_map(static fn ($d) => json_decode((string) $d, true)['token'] ?? null,
            $this->db()->table('afina_setting_profile_events')->where('version_id', $versionId)->where('event', 'activating')->pluck('data')->all())));
    }

    /** @return ?array<string, mixed> */
    private function itemOf(object $row, string $target): ?array
    {
        foreach ($this->decode($row->items) as $item) {
            if ($item['target'] === $target) {
                return $item;
            }
        }

        return null;
    }

    private function newProfile(DbConnection $db, Connection $connection, string $name, string $actor, \DateTimeImmutable $now): int
    {
        $name = trim($name);

        if ($name === '' || mb_strlen($name) > 191) {
            throw new ProfileException(ProfileException::INVALID, 'A profile has a name of 1 to 191 characters.');
        }

        return (int) $db->table('afina_setting_profiles')->insertGetId(['public_id' => bin2hex(random_bytes(12)), 'name' => $name, 'connection_id' => $connection->id(),
            'provider' => $connection->provider(), 'environment' => $connection->environment(), 'account_key' => $connection->accountKey(),
            'created_by' => $actor, 'created_at' => SettingClock::write($now)]);
    }

    /**
     * @param list<array<string, mixed>> $items
     * @param array<string, mixed> $meta
     */
    private function insertVersion(DbConnection $db, int $profileId, array $items, array $meta, string $actor, \DateTimeImmutable $now, ?int $clonedFrom = null): int
    {
        $number = (int) $db->table('afina_setting_profile_versions')->where('profile_id', $profileId)->max('version') + 1;
        $stamp = SettingClock::write($now);
        $row = ['profile_id' => $profileId, 'version' => $number, 'state' => self::DRAFT, 'items' => json_encode($items, JSON_THROW_ON_ERROR),
            'guidance' => json_encode($meta['guidance'], JSON_THROW_ON_ERROR), 'connectors' => json_encode($meta['connectors'], JSON_THROW_ON_ERROR),
            'exclusions' => json_encode($meta['exclusions'], JSON_THROW_ON_ERROR), 'effective_from' => $meta['effective_from'], 'effective_until' => $meta['effective_until'],
            'time_zone' => $meta['time_zone'], 'reviewer_user_id' => $meta['reviewer_user_id'], 'cloned_from' => $clonedFrom,
            'created_by' => $actor, 'created_at' => $stamp, 'updated_at' => $stamp];
        $row['content_hash'] = $this->contentHash($items, (object) $row);
        $db->table('afina_setting_profile_versions')->insert($row);

        return $number;
    }

    /** @param list<array<string, mixed>> $items */
    private function contentHash(array $items, object $row): string
    {
        return hash('sha256', json_encode([$items, $row->guidance, $row->connectors, $row->exclusions, $row->effective_from, $row->effective_until, $row->time_zone],
            JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
    }

    private function versionId(DbConnection $db, int $profileId, int $number): int
    {
        return (int) $db->table('afina_setting_profile_versions')->where('profile_id', $profileId)->where('version', $number)->value('id');
    }

    private function versionRow(string $ref): object
    {
        [$public, $number] = self::parse($ref);
        $profile = $this->db()->table('afina_setting_profiles')->where('public_id', $public)->value('id');

        return ($profile === null ? null : $this->db()->table('afina_setting_profile_versions')->where('profile_id', $profile)->where('version', $number)->first())
            ?? throw new ProfileException(ProfileException::NOT_FOUND, 'No such profile version.');
    }

    private function locked(DbConnection $db, ?string $ref, ?int $id = null): object
    {
        $id ??= (int) $this->versionRow((string) $ref)->id;

        return $db->table('afina_setting_profile_versions')->where('id', $id)->lockForUpdate()->first() ?? throw new ProfileException(ProfileException::NOT_FOUND, 'No such profile version.');
    }

    private function profileRow(int $id): object
    {
        return $this->db()->table('afina_setting_profiles')->where('id', $id)->first() ?? throw new ProfileException(ProfileException::NOT_FOUND, 'No such profile.');
    }

    private function refOf(int $versionId): ?string
    {
        $row = $this->db()->table('afina_setting_profile_versions')->where('id', $versionId)->first();

        return $row === null ? null : $this->profileRow((int) $row->profile_id)->public_id . '@' . $row->version;
    }

    /** @param list<string> $states */
    private function expect(object $row, array $states): void
    {
        if (!in_array($row->state, $states, true)) {
            throw new ProfileException(ProfileException::STATE, "The version is {$row->state}: " . match ($states) {
                [self::DRAFT] => 'only a draft is changed or approved. Draft a new version.',
                default => 'it was closed already.',
            });
        }
    }

    /** @return array{0: string, 1: int} */
    private static function parse(string $ref): array
    {
        return preg_match('/^([0-9a-f]{24})@([1-9][0-9]{0,8})$/D', $ref, $m) === 1 ? [$m[1], (int) $m[2]]
            : throw new ProfileException(ProfileException::NOT_FOUND, 'A profile version is named as <profile>@<version>.');
    }

    /** @param array<string, mixed> $data */
    private function event(DbConnection $db, int $versionId, string $event, string $actor, ?string $reason = null, array $data = []): void
    {
        $db->table('afina_setting_profile_events')->insert(['version_id' => $versionId, 'event' => $event, 'actor' => $actor, 'reason' => $reason,
            'data' => $data === [] ? null : json_encode($data, JSON_THROW_ON_ERROR), 'created_at' => SettingClock::write($this->now())]);
    }

    /** @return array<mixed> */
    private function decode(string $json): array
    {
        return json_decode($json, true, SettingRedactor::DEPTH, JSON_THROW_ON_ERROR);
    }

    /** Whether a place lies in or is the reviewed place. */
    private static function under(string $path, string $place): bool
    {
        return $place === '' || $path === $place || str_starts_with($path, $place . '/');
    }

    private static function overlaps(string $place, string $path): bool
    {
        return self::under($path, $place) || self::under($place, $path);
    }

    private static function escape(string $key): string
    {
        return strtr($key, ['~' => '~0', '/' => '~1']);
    }

    private function now(): \DateTimeImmutable
    {
        return SettingClock::read(SettingClock::write(Carbon::now()));
    }

    private function db(): DbConnection
    {
        return DB::connection();
    }

    private function evidence(): DecisionEvidence
    {
        return $this->app->bound(DecisionEvidence::class) ? $this->app->make(DecisionEvidence::class) : new DecisionEvidence($this->app);
    }

    /** @return array{connection_id: string, environment: string, account_key: string} */
    private static function scopeOf(object $profile): array
    {
        return ['connection_id' => (string) $profile->connection_id, 'environment' => (string) $profile->environment, 'account_key' => (string) $profile->account_key];
    }

    private function history(): SettingHistory
    {
        return $this->app->make(SettingHistory::class);
    }

    private function recorder(): SettingRecorder
    {
        return $this->app->make(SettingRecorder::class);
    }

    private function kinds(): SettingKinds
    {
        return $this->app->make(SettingKinds::class);
    }

    private function changes(): SettingChanges
    {
        return $this->app->make(SettingChanges::class);
    }

    private function guidance(): GuidanceLibrary
    {
        return $this->app->make(GuidanceLibrary::class);
    }

    private function registry(): ConnectorRegistry
    {
        return $this->app->make(ConnectorRegistry::class);
    }
}
