<?php

namespace Elcreator\aFina\Advice;

use Carbon\Carbon;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Guidance\GuidanceException;
use Elcreator\aFina\Guidance\GuidanceLibrary;
use Elcreator\aFina\Guidance\SettingHelps;
use Elcreator\aFina\Guidance\SettingId;
use Elcreator\aFina\Profiles\SettingProfiles;
use Elcreator\aFina\Security\SecretMask;
use Elcreator\aFina\Settings\Kinds\ConnectionSettingKind;
use Elcreator\aFina\Settings\SettingChange;
use Elcreator\aFina\Settings\SettingHistory;
use Elcreator\aFina\Support\AdviceNotice;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Connection as DbConnection;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Who did what about a decision, one row per act (`afina_decision_evidence`): an acknowledgment of the notice, an owner
 * decision, advice the owner reported, an adviser's own answer, a scoped confirmation and an activation. Each keeps the
 * actor, how they signed in, the time, the connection and business, the setting version, the reason and the notice or
 * guidance version. It keeps no names and no correspondence: answers stay in their own tables.
 *
 * Recording here changes no setting, sends nothing and moves no money. An acknowledgment says that a person read the
 * notice; it is no waiver, no credential check, no approval and no permission for anything. Rows are never changed: an
 * amendment, a withdrawal or a replacement is a new row naming the one before, and a later change is read as a flag.
 */
final class DecisionEvidence
{
    public const TABLE = 'afina_decision_evidence';

    public const ACKNOWLEDGMENT = 'acknowledgment';
    public const DECISION = 'owner_decision';
    public const OFFLINE = 'offline_advice';
    public const RESPONSE = 'adviser_response';
    public const CONFIRMATION = 'confirmation';
    public const ACTIVATION = 'activation';

    /** Outcomes of an owner decision. */
    public const DECIDED = 'decided';
    public const PENDING = 'pending';
    public const REFERRED = 'referred';
    public const DECLINED = 'declined';
    public const WITHDRAWN = 'withdrawn';
    /** A manager's flag on an accepted answer that they disagree with it; it withdraws and reverses nothing. */
    public const DISAGREED = 'disagreed';
    public const DECISION_OUTCOMES = [self::DECIDED, self::PENDING, self::REFERRED];

    /** Who a question is referred to. */
    public const REFERRALS = ['accountant', 'tax_adviser', 'tax_lawyer'];

    public const AMENDS = 'amends';
    public const WITHDRAWS = 'withdraws';
    public const REPLACES = 'replaces';

    /** Where a record recorded elsewhere comes from. */
    public const SOURCE_ANSWER = 'questionnaire_answer';
    public const SOURCE_PROFILE = 'profile_version';

    /** How the actor signed in. */
    public const OWNER = 'owner';
    public const ADVISER = 'adviser';
    public const AGENT = 'agent';
    /** An actor that is neither a manager nor an agent, such as a console run. */
    public const UNKNOWN = 'unknown';

    /** What none of these records does; shown with every preview (`lang/en` `evidence_does_not_*`, this English as fallback). */
    public const DOES_NOT = [
        'changes_no_setting' => 'Recording this changes no setting and sends nothing to a service.',
        'no_approval' => 'It is no approval by an adviser and no check of anybody\'s qualification.',
        'no_money' => 'It is no permission to move money.',
        'no_waiver' => 'It is no waiver of anybody\'s responsibility.',
    ];

    private const MAX_CHOICE_BYTES = 4000;
    private const MAX_DEPTH = 10;

    public function __construct(private Container $app, private ?string $connection = null)
    {
    }

    public function installed(): bool
    {
        return Schema::connection($this->connection)->hasTable(self::TABLE);
    }

    /** How an actor id signed in: `manager:` acts for the business, `mcp:` is an agent; anything else is not known. */
    public static function roleOf(string $actor): string
    {
        return match (true) {
            str_starts_with($actor, 'manager:') => self::OWNER,
            str_starts_with($actor, 'mcp:') => self::AGENT,
            default => self::UNKNOWN,
        };
    }

    /**
     * What acknowledging the notice records, with the notice text and the hash to confirm it. Reading this or the
     * notice records nothing.
     *
     * @param ?string $connectionId null: for the whole site
     * @return array<string, mixed>
     */
    public function previewAcknowledgment(?string $connectionId, string $actor): array
    {
        $scope = $this->scope($connectionId);
        $notice = AdviceNotice::for($this->app->bound('translator') ? $this->app->make('translator') : null);
        $view = ['kind' => self::ACKNOWLEDGMENT, 'notice_version' => $notice->version(), 'notice' => $notice->plain(), 'scope' => $scope['view'],
            'standing' => $this->standingAcknowledgment($scope, $actor)?->id, 'latest' => $this->latestAcknowledgment($scope['connection_id'], $actor),
            'does_not' => $this->doesNot()];

        // The account is confirmed with the preview but not shown.
        return $view + ['hash' => self::hash($view + ['account' => $scope['row']['account_key']])];
    }

    /**
     * Records that $actor read the notice version the preview showed.
     *
     * @throws EvidenceException STALE when the notice or scope changed since the preview, DUPLICATE when it stands already
     */
    public function acknowledge(?string $connectionId, string $hash, string $actor): int
    {
        $this->require();
        $preview = $this->previewAcknowledgment($connectionId, $actor);

        if ($preview['standing'] !== null) {
            throw new EvidenceException(EvidenceException::DUPLICATE, 'You acknowledged this version of the notice already.', (int) $preview['standing']);
        }

        if (!hash_equals($preview['hash'], $hash)) {
            throw new EvidenceException(EvidenceException::STALE, 'The notice changed since it was shown. Read it again.');
        }

        $scope = $this->scope($connectionId);
        $latest = (int) $preview['latest'];

        return $this->insert($scope['row'] + ['kind' => self::ACKNOWLEDGMENT, 'outcome' => 'acknowledged', 'role' => self::roleOf($actor), 'actor' => $actor,
            'notice_version' => $preview['notice_version'], 'shown_hash' => $hash],
            self::key('acknowledgment', $scope['connection_id'], $actor, (string) $preview['notice_version'], (string) $latest));
    }

    /**
     * What an owner decision would record, exactly as it will be stored, with the hash to confirm it.
     *
     * @param string $outcome decided (with $choice), pending (the question stays open) or referred (with $referral)
     * @param ?int $prior the decision this amends or replaces; required while one stands
     * @param list<string> $guidance id@version the owner relied on
     * @return array<string, mixed>
     */
    public function previewDecision(string $connectionId, string $subject, string $outcome, mixed $choice = null, ?string $referral = null, ?string $reason = null,
        ?int $prior = null, ?string $relation = null, array $guidance = []): array
    {
        $this->require();

        return $this->decisionDraft($connectionId, $subject, $outcome, $choice, $referral, $reason, $prior, $relation, $guidance)['view'];
    }

    /**
     * Records the decision the preview showed. It changes no setting: applying a value is a settings change of its own.
     *
     * @throws EvidenceException STALE when anything moved since the preview, DUPLICATE when it was recorded already
     */
    public function decide(string $connectionId, string $subject, string $outcome, string $hash, string $actor, mixed $choice = null, ?string $referral = null,
        ?string $reason = null, ?int $prior = null, ?string $relation = null, array $guidance = []): int
    {
        $this->require();
        $this->duplicate($connectionId, $hash);
        $draft = $this->decisionDraft($connectionId, $subject, $outcome, $choice, $referral, $reason, $prior, $relation, $guidance);

        return $this->confirmDraft($draft, $hash, $actor);
    }

    /**
     * Withdraws an acknowledgment or an owner decision. The record stays; approvals that relied on it are flagged.
     *
     * @return array<string, mixed> the preview, when $hash is null; else ['id' => the withdrawal]
     */
    public function withdraw(int $id, string $connectionId, string $actor, ?string $reason = null, ?string $hash = null): array
    {
        $this->require();
        $hash === null || $this->duplicate($connectionId, $hash);
        $row = $this->row($id, $connectionId);

        if ($row->kind === self::DECISION) {
            $draft = $this->decisionDraft($connectionId, (string) $row->subject, self::WITHDRAWN, null, null, $reason, $id, self::WITHDRAWS, []);

            return $hash === null ? $draft['view'] : ['id' => $this->confirmDraft($draft, $hash, $actor)];
        }

        if ($row->kind !== self::ACKNOWLEDGMENT || $row->outcome === self::WITHDRAWN) {
            throw new EvidenceException(EvidenceException::INVALID, 'Only an acknowledgment or an owner decision is withdrawn here; approvals and answers are withdrawn where they were made.');
        }

        if ($row->actor !== $actor) {
            throw new EvidenceException(EvidenceException::INVALID, 'Only the person who acknowledged the notice withdraws it.');
        }

        $latest = $this->latestAcknowledgment((string) $row->connection_id, $actor, $this->scope($connectionId)['row']);
        $view = ['kind' => self::ACKNOWLEDGMENT, 'outcome' => self::WITHDRAWN, 'prior' => ['id' => $id, 'relation' => self::WITHDRAWS], 'latest' => $latest,
            'reason' => self::reason($reason), 'does_not' => $this->doesNot()];
        $view['hash'] = self::hash($view);

        if ($hash === null) {
            return $view;
        }

        if ($latest !== $id || !hash_equals($view['hash'], $hash)) {
            throw new EvidenceException(EvidenceException::STALE, 'This acknowledgment was withdrawn or replaced already.');
        }

        return ['id' => $this->insert(['kind' => self::ACKNOWLEDGMENT, 'outcome' => self::WITHDRAWN, 'role' => self::roleOf($actor), 'actor' => $actor,
            'connection_id' => $row->connection_id, 'environment' => $row->environment, 'account_key' => $row->account_key, 'notice_version' => $row->notice_version,
            'reason' => $view['reason'], 'prior_id' => $id, 'relation' => self::WITHDRAWS, 'shown_hash' => $hash],
            self::key('acknowledgment', (string) $row->connection_id, $actor, (string) $row->notice_version,
                (string) $this->latestAcknowledgment((string) $row->connection_id, $actor)))];
    }

    /**
     * Appends a row inside the caller's transaction, for the steps recorded elsewhere (answers, reviews, profile
     * approvals and activations). Nothing happens while the table is not installed.
     *
     * @param array<string, mixed> $row
     * @return ?int the new row, or the one stored before under the same key
     */
    public function append(ConnectionInterface $db, array $row, string $key): ?int
    {
        if (!$this->installed()) {
            return null;
        }

        $key = hash('sha256', 'source:' . $key);
        $existing = $db->table(self::TABLE)->where('submission_key', $key)->value('id');

        if ($existing !== null) {
            return (int) $existing;
        }

        return (int) $db->table(self::TABLE)->insertGetId(self::normal(self::bound($db, $row)) + ['submission_key' => $key, 'created_at' => Carbon::now()->utc()]);
    }

    /**
     * The newest row of a kind recorded for a source, such as the answer an acceptance relies on. A withdrawal is of the
     * same kind as what it withdraws: name the $outcome where one can exist.
     */
    public function ofSource(string $type, string $id, string $kind, ?string $outcome = null): ?int
    {
        if (!$this->installed()) {
            return null;
        }

        $found = $this->db()->table(self::TABLE)->where('source_type', $type)->where('source_id', $id)->where('kind', $kind)
            ->when($outcome !== null, static fn ($q) => $q->where('outcome', $outcome))->max('id');

        return $found === null ? null : (int) $found;
    }

    /**
     * The setting behind a decision of a connection: its version and the fingerprint of the decided field.
     *
     * @return array{setting_hash: ?string, setting_revision: ?int, fingerprint: ?string}
     */
    public function settingOf(string $subject, Connection $connection): array
    {
        $out = ['setting_hash' => null, 'setting_revision' => null, 'fingerprint' => null];

        try {
            if (SettingId::parse($subject)->kind !== SettingId::CONNECTION) {
                return $out;
            }
        } catch (GuidanceException) {
            return $out;
        }

        $key = ConnectionSettingKind::key($connection);

        try {
            $revision = $this->app->make(SettingHistory::class)->latest($key)?->revision;
        } catch (\Throwable) {
            $revision = null;
        }

        return ['setting_hash' => $key->hash, 'setting_revision' => $revision, 'fingerprint' => $this->board()->fingerprint($subject, $connection->id())];
    }

    /**
     * Every record of a connection, the newest first, with what stands and what needs review now.
     *
     * @param bool $personal with the actor and the reason: manager pages only
     * @return list<array<string, mixed>>
     */
    public function history(string $connectionId, ?string $subject = null, bool $personal = false, int $limit = 200): array
    {
        if (!$this->installed()) {
            return [];
        }

        $query = $this->db()->table(self::TABLE)->where('connection_id', $connectionId)->orderByDesc('id')->limit(max(1, min($limit, 500)));

        if ($subject !== null) {
            $query->where('subject', $subject);
        }

        return array_map(fn (object $row) => $this->view($row, $personal), $query->get()->all());
    }

    /**
     * One record and what it relies on, down to the first: an activation, the confirmation it applied, the answer
     * confirmed. Records it amends or replaces follow under `prior`.
     *
     * @return list<array<string, mixed>>
     */
    public function trace(int $id, string $connectionId, bool $personal = false): array
    {
        $out = [];
        $seen = [];
        $row = $this->installed() ? $this->db()->table(self::TABLE)->where('id', $id)->where('connection_id', $connectionId)->first() : null;

        if ($row === null) {
            throw new EvidenceException(EvidenceException::NOT_FOUND, 'No such record for this connection.');
        }

        while ($row !== null && !isset($seen[$row->id]) && count($out) < self::MAX_DEPTH) {
            $seen[$row->id] = true;
            $out[] = $this->view($row, $personal);
            $next = $row->basis_id ?? $row->prior_id;
            $row = $next === null ? null : $this->db()->table(self::TABLE)->where('id', $next)->where('connection_id', $connectionId)->first();
        }

        return $out;
    }

    /**
     * The history of a connection to hand over: no actor, no reason, no account. Each row says whether a reason was
     * given, so the full record can be asked for.
     *
     * Records of a connection that is gone or moved are still exported; '' exports the acknowledgments of the site.
     *
     * @param ?int $after the `next` of the page before
     * @return array{connection: string, exported_at: string, notice_version: string, records: list<array<string, mixed>>, next: ?int}
     */
    public function export(string $connectionId, ?int $after = null, int $limit = 500): array
    {
        $limit = max(1, min($limit, 500));
        $rows = !$this->installed() ? [] : $this->db()->table(self::TABLE)->where('connection_id', $connectionId)->where('id', '>', (int) $after)->orderBy('id')
            ->limit($limit + 1)->get()->all();

        if ($rows === [] && $after === null && $connectionId !== '') {
            $this->scope($connectionId);
        }

        $more = count($rows) > $limit;
        $rows = array_slice($rows, 0, $limit);

        return ['connection' => $connectionId, 'exported_at' => Carbon::now()->utc()->format('Y-m-d\TH:i:s\Z'), 'notice_version' => AdviceNotice::VERSION,
            'records' => array_map(fn (object $row) => $this->view($row, false), $rows), 'next' => $more ? (int) end($rows)->id : null];
    }

    /**
     * Why a record no longer stands as it was, read now: it was amended, replaced or withdrawn, what it relies on was,
     * the decided setting has another value, the notice has a new version, the connection moved, or the approved
     * profile was flagged. History is never changed for it.
     *
     * @return list<string>
     */
    public function flags(object $row): array
    {
        $flags = [];
        $depth = 0;
        $current = $row;

        while ($current !== null && $depth++ < self::MAX_DEPTH) {
            $own = $current === $row;
            $later = $this->db()->table(self::TABLE)->where('prior_id', $current->id)->orderBy('id')->value('relation');

            if ($later !== null) {
                $flags[] = $own ? 'superseded' : 'basis_changed';
            }

            if ($own && $this->settingMoved($current)) {
                $flags[] = 'setting_changed';
            }

            if ($own && $current->kind === self::ACKNOWLEDGMENT && $current->outcome !== self::WITHDRAWN && (string) $current->notice_version !== AdviceNotice::VERSION) {
                $flags[] = 'notice_changed';
            }

            if ($own && $current->kind === self::ACTIVATION && $current->outcome === 'planned' && $current->change_id !== null && $this->planFailed((int) $current->change_id)) {
                $flags[] = 'plan_not_applied';
            }

            if ($current->source_type === self::SOURCE_PROFILE && in_array($current->kind, [self::CONFIRMATION, self::ACTIVATION], true) && $this->profileFlagged($current)) {
                $flags[] = 'profile_flagged';
            }

            $current = $current->basis_id === null ? null : $this->db()->table(self::TABLE)->where('id', $current->basis_id)->first();
        }

        if ($row->connection_id !== '' && $this->connectionOf((string) $row->connection_id, (string) $row->environment, (string) $row->account_key) === null) {
            $flags[] = 'scope_changed';
        }

        return array_values(array_unique($flags));
    }

    /** @return array<string, mixed> */
    private function view(object $row, bool $personal): array
    {
        $flags = $this->flags($row);
        $later = $this->db()->table(self::TABLE)->where('prior_id', $row->id)->orderBy('id')->first(['id', 'relation']);
        $view = [
            'id' => (int) $row->id, 'kind' => (string) $row->kind, 'outcome' => (string) $row->outcome, 'role' => (string) $row->role,
            'at' => Carbon::parse((string) $row->created_at, 'UTC')->format('Y-m-d\TH:i:s.v\Z'),
            'connection_id' => (string) $row->connection_id, 'environment' => (string) $row->environment, 'subject' => (string) $row->subject,
            'setting' => $row->setting_hash === null ? null : ['hash' => (string) $row->setting_hash, 'revision' => $row->setting_revision === null ? null : (int) $row->setting_revision],
            'choice' => $row->choice === null ? null : json_decode((string) $row->choice, true, 64, JSON_THROW_ON_ERROR)['value'],
            'referral' => $row->referral, 'notice_version' => $row->notice_version,
            'guidance' => $row->guidance === null ? [] : json_decode((string) $row->guidance, true, 8, JSON_THROW_ON_ERROR),
            'source' => $row->source_type === null ? null : ['type' => (string) $row->source_type, 'id' => (string) $row->source_id],
            'change_id' => $row->change_id === null ? null : (int) $row->change_id, 'basis_id' => $row->basis_id === null ? null : (int) $row->basis_id,
            'prior' => $row->prior_id === null ? null : ['id' => (int) $row->prior_id, 'relation' => (string) $row->relation],
            'followed_by' => $later === null ? null : ['id' => (int) $later->id, 'relation' => (string) $later->relation],
            'flags' => $flags,
            // A record somebody amended, replaced or withdrew is history; the record that followed it is the one to review.
            'needs_review' => in_array($row->kind, [self::CONFIRMATION, self::ACTIVATION, self::DECISION], true) && $row->outcome !== self::WITHDRAWN && $later === null
                // A disagreement asked for nothing but the undo that changed what it relies on.
                && array_diff($flags, $row->outcome === self::DISAGREED ? ['basis_changed'] : []) !== [],
            'reason_given' => $row->reason !== null,
        ];

        return $personal ? $view + ['actor' => (string) $row->actor, 'reason' => $row->reason] : $view;
    }

    /** @return array{view: array<string, mixed>, row: array<string, mixed>, key: string} */
    private function decisionDraft(string $connectionId, string $subject, string $outcome, mixed $choice, ?string $referral, ?string $reason, ?int $prior, ?string $relation,
        array $guidance): array
    {
        $scope = $this->scope($connectionId);
        $connection = $scope['live'];
        $subject = trim($subject);
        $priorRow = $prior === null ? null : $this->row($prior, $connectionId);
        $decisions = fn () => $this->db()->table(self::TABLE)->where('connection_id', $connectionId)->where('subject', $subject)->where('kind', self::DECISION)->whereNull('source_type');
        // The newest record of any business keys the submission; only one of the current business can stand.
        $latest = (int) $decisions()->max('id');
        $standing = $this->inScope($decisions(), $scope['row'])->orderByDesc('id')->first();
        $standing = $standing !== null && $standing->outcome !== self::WITHDRAWN ? $standing : null;

        try {
            SettingId::parse($subject);
        } catch (GuidanceException) {
            throw new EvidenceException(EvidenceException::INVALID, 'The subject is a setting id such as connection:example.gift_cards.');
        }

        $question = $this->board()->questions()[AdviceNotes::key($subject, $connectionId)] ?? null;

        if ($question === null && $standing === null) {
            throw new EvidenceException(EvidenceException::NOT_FOUND, "{$subject} is no decision the checks list for this connection.");
        }

        if ($outcome !== self::WITHDRAWN && !in_array($outcome, self::DECISION_OUTCOMES, true)) {
            throw new EvidenceException(EvidenceException::INVALID, 'The outcome is one of ' . implode(', ', self::DECISION_OUTCOMES) . '.');
        }

        if ($outcome === self::WITHDRAWN && $priorRow === null) {
            throw new EvidenceException(EvidenceException::INVALID, 'A withdrawal names the decision it withdraws.');
        }

        if ($priorRow !== null) {
            if ($priorRow->kind !== self::DECISION || $priorRow->subject !== $subject || $priorRow->outcome === self::WITHDRAWN) {
                throw new EvidenceException(EvidenceException::INVALID, 'An owner decision amends, replaces or withdraws an earlier decision on the same question.');
            }

            if ($standing === null || (int) $standing->id !== (int) $priorRow->id) {
                throw new EvidenceException(EvidenceException::STALE, 'That decision was amended, replaced or withdrawn already. Start from the newest one.');
            }

            $allowed = $outcome === self::WITHDRAWN ? [self::WITHDRAWS] : [self::AMENDS, self::REPLACES];

            if (!in_array($relation, $allowed, true)) {
                throw new EvidenceException(EvidenceException::INVALID, 'Say whether this ' . implode(' or ', $allowed) . ' the earlier decision.');
            }
        } elseif ($standing !== null) {
            throw new EvidenceException(EvidenceException::INVALID, "A decision stands already (record {$standing->id}): amend, replace or withdraw it.");
        } else {
            $relation = null;
        }

        $choices = [];

        if ($this->app->bound(SettingHelps::class)) {
            $choices = array_column($this->app->make(SettingHelps::class)->view($subject)['choices'] ?? [], 'text', 'value');
        }

        $shownChoice = null;

        if ($outcome === self::DECIDED) {
            $key = is_bool($choice) ? (int) $choice : (is_scalar($choice) ? (string) $choice : '');

            if ($choice === null || ($choices !== [] && !array_key_exists($key, $choices))) {
                throw new EvidenceException(EvidenceException::INVALID, $choices === [] ? 'Say what was decided.' : 'Choose one of the values the question offers.');
            }

            $shownChoice = ['value' => is_array($choice) ? SecretMask::tree($choice, [], 300) : (is_string($choice) ? SecretMask::redact($choice, 300) : $choice),
                'text' => $choices[$key] ?? null];

            if (strlen((string) json_encode($shownChoice['value'])) > self::MAX_CHOICE_BYTES) {
                throw new EvidenceException(EvidenceException::INVALID, 'The choice is too long to record.');
            }
        } elseif ($choice !== null) {
            throw new EvidenceException(EvidenceException::INVALID, 'Only a decided question has a choice.');
        }

        if ($outcome === self::REFERRED) {
            if (!in_array($referral, self::REFERRALS, true)) {
                throw new EvidenceException(EvidenceException::INVALID, 'Refer the question to one of ' . implode(', ', self::REFERRALS) . '.');
            }
        } else {
            $referral = null;
        }

        $guidance = array_values(array_unique(array_map('strval', $guidance)));
        sort($guidance);

        foreach ($guidance as $ref) {
            if ($this->guidance()?->version($ref) === null) {
                throw new EvidenceException(EvidenceException::INVALID, "No installed package has the guidance {$ref}.");
            }
        }

        $setting = $this->settingOf($subject, $connection);
        $label = $this->app->bound(SettingHelps::class) ? $this->app->make(SettingHelps::class)->label($subject) : $subject;
        $view = [
            'kind' => self::DECISION, 'subject' => $subject, 'label' => $label, 'question' => $question === null ? null : (string) $question['topic'],
            'outcome' => $outcome, 'choice' => $shownChoice, 'referral' => $referral, 'reason' => self::reason($reason), 'guidance' => $guidance,
            'scope' => $scope['view'] + ['setting_revision' => $setting['setting_revision']],
            'prior' => $priorRow === null ? null : ['id' => (int) $priorRow->id, 'relation' => $relation, 'outcome' => (string) $priorRow->outcome],
            'notice_version' => AdviceNotice::VERSION, 'latest' => $latest, 'fingerprint' => $setting['fingerprint'], 'does_not' => $this->doesNot(),
            'account' => $scope['row']['account_key'],
        ];
        $view['hash'] = self::hash($view);
        unset($view['fingerprint'], $view['account']);

        return ['view' => $view, 'row' => $scope['row'] + $setting + [
            'kind' => self::DECISION, 'outcome' => $outcome, 'subject' => $subject, 'choice' => $shownChoice === null ? null : ['value' => $shownChoice['value']],
            'referral' => $referral, 'notice_version' => AdviceNotice::VERSION, 'guidance' => $guidance === [] ? null : $guidance, 'reason' => $view['reason'],
            'prior_id' => $priorRow?->id, 'relation' => $relation, 'shown_hash' => $view['hash'],
        ], 'key' => self::key('decision', $connectionId, $subject, (string) $latest)];
    }

    /** @param array{view: array<string, mixed>, row: array<string, mixed>, key: string} $draft */
    private function confirmDraft(array $draft, string $hash, string $actor): int
    {
        if (!hash_equals($draft['view']['hash'], $hash)) {
            throw new EvidenceException(EvidenceException::STALE, 'The decision, its setting or its question changed since it was shown. Preview it again.');
        }

        return $this->insert($draft['row'] + ['role' => self::roleOf($actor), 'actor' => $actor], $draft['key']);
    }

    /** A preview confirmed before is a second submission: a hash names what was shown, with the newest record it followed. */
    private function duplicate(string $connectionId, string $hash): bool
    {
        $same = $hash === '' ? null : $this->db()->table(self::TABLE)->where('connection_id', $connectionId)->where('shown_hash', $hash)->value('id');

        if ($same !== null) {
            throw new EvidenceException(EvidenceException::DUPLICATE, 'This was recorded already.', (int) $same);
        }

        return false;
    }

    /** @param array<string, mixed> $row */
    private function insert(array $row, string $key): int
    {
        try {
            return (int) $this->db()->transaction(fn (DbConnection $db) => $db->table(self::TABLE)
                ->insertGetId(self::normal(self::bound($db, $row)) + ['submission_key' => $key, 'created_at' => Carbon::now()->utc()]));
        } catch (UniqueConstraintViolationException) {
            $existing = $this->db()->table(self::TABLE)->where('submission_key', $key)->first(['id', 'shown_hash']);

            throw $existing !== null && hash_equals((string) $existing->shown_hash, (string) ($row['shown_hash'] ?? ''))
                ? new EvidenceException(EvidenceException::DUPLICATE, 'This was recorded already.', (int) $existing->id)
                : new EvidenceException(EvidenceException::STALE, 'Somebody recorded another decision meanwhile. Preview it again.');
        }
    }

    /**
     * The account a record of a connection is kept under, resolved under the connection's row lock as
     * ConnectionRepository::bindAccountKey() moves records: a provisional key bound meanwhile becomes the real one. An
     * empty one, from a source that keeps no provisional key, is the connection's key now.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function bound(ConnectionInterface $db, array $row): array
    {
        if ((string) ($row['connection_id'] ?? '') === '') {
            return $row;
        }

        $key = (string) ($row['account_key'] ?? '');
        $key = $key !== '' ? $key : (string) $db->table('afina_connections')->where('id', $row['connection_id'])->value('account_key');
        $row['account_key'] = $db instanceof DbConnection ? ConnectionRepository::currentAccountKey($db, $key) : $key;

        return $row;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function normal(array $row): array
    {
        foreach (['choice', 'guidance'] as $json) {
            $row[$json] = ($row[$json] ?? null) === null ? null : json_encode($row[$json], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
        }

        $row['actor'] = mb_substr((string) $row['actor'], 0, 64);
        $row['subject'] = mb_substr((string) ($row['subject'] ?? ''), 0, 320);
        $row['reason'] = self::reason($row['reason'] ?? null);

        return $row;
    }

    /**
     * The connection and business a record belongs to. Unknown connections are not found.
     *
     * @return array{connection_id: string, live: ?Connection, view: array<string, mixed>, row: array<string, string>}
     */
    private function scope(?string $connectionId): array
    {
        if ($connectionId === null || $connectionId === '') {
            return ['connection_id' => '', 'live' => null, 'view' => ['connection' => null, 'provider' => null, 'environment' => null],
                'row' => ['connection_id' => '', 'environment' => '', 'account_key' => '']];
        }

        try {
            $connection = $this->app->make(ConnectionRepository::class)->get($connectionId);
        } catch (\Throwable) {
            throw new EvidenceException(EvidenceException::NOT_FOUND, 'No such connection.');
        }

        // A provisional key keeps a record with this connection until binding moves it to the business bound first.
        $account = $connection->accountKey();

        return ['connection_id' => $connection->id(), 'live' => $connection,
            'view' => ['connection' => $connection->id(), 'provider' => $connection->provider(), 'environment' => $connection->environment()],
            'row' => ['connection_id' => $connection->id(), 'environment' => $connection->environment(), 'account_key' => $account]];
    }

    /** Records of the business $scope names, as connectionOf() reads them. */
    private function inScope(Builder $query, array $scope): Builder
    {
        return $query->where('environment', $scope['environment'])->where('account_key', $scope['account_key']);
    }

    private function connectionOf(string $connectionId, string $environment, string $account): ?Connection
    {
        try {
            $connection = $this->app->make(ConnectionRepository::class)->get($connectionId);
        } catch (\Throwable) {
            return null;
        }

        return $connection->environment() !== $environment || $connection->accountKey() !== $account ? null : $connection;
    }

    /** A record of this connection; one of another connection or business is not found. */
    private function row(int $id, string $connectionId): object
    {
        $row = $this->installed() ? $this->db()->table(self::TABLE)->where('id', $id)->where('connection_id', $connectionId)->first() : null;

        if ($row === null || ($connectionId !== '' && $this->connectionOf($connectionId, (string) $row->environment, (string) $row->account_key) === null)) {
            throw new EvidenceException(EvidenceException::NOT_FOUND, 'No such record for this connection.');
        }

        return $row;
    }

    /**
     * @param ?array<string, string> $scope the business to read; null: the newest of any business, which keys a submission
     */
    private function latestAcknowledgment(string $connectionId, string $actor, ?array $scope = null): int
    {
        if (!$this->installed()) {
            return 0;
        }

        $query = $this->db()->table(self::TABLE)->where('kind', self::ACKNOWLEDGMENT)->where('connection_id', $connectionId)->where('actor', $actor);

        return (int) ($scope === null ? $query : $this->inScope($query, $scope))->max('id');
    }

    /** @param array{connection_id: string, row: array<string, string>} $scope */
    private function standingAcknowledgment(array $scope, string $actor): ?object
    {
        if (!$this->installed()) {
            return null;
        }

        $row = $this->inScope($this->db()->table(self::TABLE)->where('kind', self::ACKNOWLEDGMENT)->where('connection_id', $scope['connection_id'])->where('actor', $actor), $scope['row'])
            ->orderByDesc('id')->first();

        return $row !== null && $row->outcome !== self::WITHDRAWN && (string) $row->notice_version === AdviceNotice::VERSION ? $row : null;
    }

    /** A planned change that was cancelled, refused on its day or is gone: the activation never took place. */
    private function planFailed(int $changeId): bool
    {
        $status = $this->db()->table('afina_setting_changes')->where('id', $changeId)->value('status');

        return !in_array($status, [SettingChange::SCHEDULED, SettingChange::APPLIED], true);
    }

    /** The decided field holds neither the value it held when this was recorded nor the value this decided. */
    private function settingMoved(object $row): bool
    {
        if ($row->fingerprint === null || $row->connection_id === '') {
            return false;
        }

        $now = $this->board()->fingerprint((string) $row->subject, (string) $row->connection_id);

        if ($now === $row->fingerprint) {
            return false;
        }

        if ($row->choice !== null && $row->outcome === self::DECIDED) {
            $value = json_decode((string) $row->choice, true, 64, JSON_THROW_ON_ERROR)['value'];

            return $now !== hash('sha256', json_encode([(string) $row->subject, (string) $row->connection_id, $value], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
        }

        return true;
    }

    private function profileFlagged(object $row): bool
    {
        try {
            $profiles = $this->app->bound(SettingProfiles::class) ? $this->app->make(SettingProfiles::class) : new SettingProfiles($this->app);

            return (bool) ($profiles->version((string) $row->subject)['needs_review'] ?? false);
        } catch (\Throwable) {
            return true;
        }
    }

    /** @return list<string> */
    private function doesNot(): array
    {
        $translator = $this->app->bound('translator') ? $this->app->make('translator') : null;
        $out = [];

        foreach (self::DOES_NOT as $key => $english) {
            $full = 'aFina::global.evidence_does_not_' . $key;
            $found = $translator?->get($full);
            $out[] = is_string($found) && $found !== $full ? $found : $english;
        }

        return $out;
    }

    private function require(): void
    {
        if (!$this->installed()) {
            throw new EvidenceException(EvidenceException::INVALID, 'Run the aFina migrations first.');
        }
    }

    private function guidance(): ?GuidanceLibrary
    {
        return $this->app->bound(GuidanceLibrary::class) ? $this->app->make(GuidanceLibrary::class) : null;
    }

    private function board(): AdviceBoard
    {
        return $this->app->bound(AdviceBoard::class) ? $this->app->make(AdviceBoard::class) : new AdviceBoard($this->app);
    }

    private static function reason(?string $reason): ?string
    {
        $reason = $reason === null ? '' : trim($reason);

        return $reason === '' ? null : mb_substr(SecretMask::redact($reason, 500), 0, 500);
    }

    /** @param array<string, mixed> $view */
    private static function hash(array $view): string
    {
        return hash('sha256', json_encode($view, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRESERVE_ZERO_FRACTION));
    }

    private static function key(string ...$parts): string
    {
        return hash('sha256', implode("\n", $parts));
    }

    private function db(): DbConnection
    {
        return DB::connection($this->connection);
    }
}
