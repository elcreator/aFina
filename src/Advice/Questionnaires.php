<?php

namespace Elcreator\aFina\Advice;

use Carbon\Carbon;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Documents\DocumentDates;
use Elcreator\aFina\Guidance\SettingHelps;
use Elcreator\aFina\Guidance\SettingId;
use Elcreator\aFina\Security\SecretMask;
use Elcreator\aFina\Settings\EffectiveDate;
use Elcreator\aFina\Settings\Kinds\ConnectionSettingKind;
use Elcreator\aFina\Settings\SettingChange;
use Elcreator\aFina\Settings\SettingChanges;
use Elcreator\aFina\Settings\SettingException;
use Elcreator\aFina\Settings\SettingHistory;
use Elcreator\aFina\Settings\SettingPreview;
use Elcreator\aFina\Settings\SettingProposal;
use Elcreator\aFina\Setup\SetupException;
use Elcreator\aFina\Setup\SetupRole;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Connection as DbConnection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Open decisions of one connection put to one named accountant. The owner drafts the questions, previews exactly what
 * the accountant will see and shares it with an expiry; the accountant, signed in to their own manager account, reads
 * that snapshot and proposes answers. An answer changes nothing: a person who manages aFina reviews it, and a proposed
 * value of a connection setting is applied only through the preview and token of {@see SettingChanges}.
 *
 * The scope of a request is read from its row, never from the caller: the connection, its environment, the questions
 * and the revision. A request of another account, another connection or one that does not exist look the same.
 * Requests, answers and events are evidence: answers and events are never changed.
 */
final class Questionnaires
{
    public const TABLE = 'afina_questionnaires';
    public const ANSWERS = 'afina_questionnaire_answers';
    public const EVENTS = 'afina_questionnaire_events';

    public const DRAFT = 'draft';
    public const SHARED = 'shared';
    public const REVOKED = 'revoked';
    /** Read from the expiry, never stored. */
    public const EXPIRED = 'expired';

    /** Who gave the answer: the recipient on their screen, or the owner who entered advice received offline. */
    public const ACCOUNTANT = 'accountant';
    public const OWNER = 'owner';

    /** Where an answer stands. Only a submitted answer can be reviewed. */
    public const SUBMITTED = 'submitted';
    public const SUPERSEDED = 'superseded';
    public const OUTDATED = 'outdated';
    public const ACCEPTED = 'accepted';
    public const APPLIED = 'applied';
    /** Accepted, and the value is stored for the planned date: the setting has not changed yet. */
    public const PLANNED = 'planned';
    public const REJECTED = 'rejected';
    /** Accepted, and the change it made was taken back by an undo: reverted, or cancelled while it was planned. */
    public const UNDONE = 'undone';
    /** How an undo takes the change back: a new version with the earlier value, or cancelling the plan. */
    public const UNDO_REVERT = 'revert';
    public const UNDO_CANCEL = 'cancel';
    /** The change is taken back already (reverted elsewhere, cancelled, or by an undo that stopped): only the record is left. */
    public const UNDO_RECORD = 'record';

    /** The longest a request stays open. */
    public const MAX_DAYS = 90;
    /** The last day of a request shared without one, in days from today. */
    public const DEFAULT_DAYS = 30;

    private const REVIEWS = [self::ACCEPTED, self::APPLIED, self::PLANNED, self::REJECTED];
    /** An acceptance that changes a setting holds the answer while it does, and lets it go when the change fails. */
    private const CLAIM = 'accepting';
    private const RELEASE = 'accept_failed';
    /** After this, a claim is taken for one whose acceptance stopped half way, and can be finished or reviewed anew. */
    private const CLAIM_SECONDS = 600;
    /** A manager's flag that they disagree with an accepted answer. It changes no setting and reverses nothing. */
    private const DISAGREED = 'disagreed';
    private const MAX_VALUE_BYTES = 4000;

    public function __construct(private Container $app, private ?string $connection = null)
    {
    }

    public function installed(): bool
    {
        return Schema::connection($this->connection)->hasTable(self::TABLE);
    }

    /**
     * Drafts a request. Nobody but the owner sees it until it is shared.
     *
     * @param list<string> $subjects setting ids of decisions the setup checks list as open for this connection
     * @param ?string $reason null when none was given
     * @throws QuestionnaireException NOT_FOUND for an unknown connection or a question it does not have, INVALID
     */
    public function draft(string $connectionId, int $recipientUserId, string $recipientName, array $subjects, string $actor, ?string $effectiveOn = null, ?string $timeZone = null, ?string $reason = null): string
    {
        $connection = $this->connectionOf($connectionId);

        if ($recipientUserId <= 0) {
            throw new QuestionnaireException(QuestionnaireException::INVALID, 'Name the manager account of the accountant.');
        }

        if (!AdviceNotes::named($recipientName)) {
            throw new QuestionnaireException(QuestionnaireException::INVALID, 'Name the accountant, not only their role.');
        }

        $effective = $this->effective($effectiveOn, $timeZone);
        $items = $this->items($connection, $subjects);
        $now = Carbon::now()->utc();
        $id = bin2hex(random_bytes(12));
        $row = [
            'public_id' => $id,
            'connection_id' => $connection->id(),
            'environment' => $connection->environment(),
            'account_key' => $connection->accountKeyProvisional() ? '' : $connection->accountKey(),
            'recipient_user_id' => $recipientUserId,
            'recipient_name' => mb_substr(SecretMask::redact(trim($recipientName), 191), 0, 191),
            'state' => self::DRAFT,
            'revision' => 1,
            'items' => json_encode($items, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'items_hash' => self::hash($items, $effective),
            'effective_on' => $effective?->date,
            'time_zone' => $effective?->timeZone,
            'created_by' => mb_substr($actor, 0, 64),
            'created_at' => $now,
            'updated_at' => $now,
        ];

        $this->db()->transaction(function (DbConnection $db) use ($row, $actor, $reason) {
            $pk = (int) $db->table(self::TABLE)->insertGetId($row);
            $this->event($db, $pk, null, 'drafted', 1, $actor, $this->reason($reason), ['questions' => array_column(json_decode($row['items'], true), 'subject')]);
        });

        return $id;
    }

    /**
     * Changes the questions of a request. A shared one goes back to a draft with a new revision: the accountant can
     * neither read nor answer it until the owner previews and shares it again, and answers to questions that changed
     * are outdated.
     *
     * @param list<string> $subjects
     * @return int the revision
     */
    public function edit(string $id, array $subjects, string $actor, ?string $reason = null, ?string $effectiveOn = null, ?string $timeZone = null): int
    {
        $row = $this->row($id);

        if ($row->state === self::REVOKED) {
            throw new QuestionnaireException(QuestionnaireException::CLOSED, 'The request was revoked: draft a new one.');
        }

        $connection = $this->liveConnection($row) ?? throw new QuestionnaireException(QuestionnaireException::CLOSED, 'The connection of this request is gone or is another one now.');
        $effective = $this->effective($effectiveOn, $timeZone);
        $items = $this->items($connection, $subjects);
        $hash = self::hash($items, $effective);

        if (hash_equals((string) $row->items_hash, $hash)) {
            return (int) $row->revision;
        }

        $revision = (int) $row->revision + 1;

        $this->db()->transaction(function (DbConnection $db) use ($row, $items, $hash, $effective, $revision, $actor, $reason) {
            // Revoking keeps the revision: the state read must still hold, or a revoked request would come back as a draft.
            $updated = $db->table(self::TABLE)->where('id', $row->id)->where('revision', $row->revision)->where('state', $row->state)->update([
                'state' => self::DRAFT, 'revision' => $revision, 'items' => json_encode($items, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), 'items_hash' => $hash,
                'effective_on' => $effective?->date, 'time_zone' => $effective?->timeZone, 'updated_at' => Carbon::now()->utc(),
            ]);

            if ($updated !== 1) {
                throw new QuestionnaireException(QuestionnaireException::STALE, 'Somebody changed the request meanwhile: read it again.');
            }

            $this->event($db, (int) $row->id, null, 'edited', $revision, $actor, $this->reason($reason), ['questions' => array_column($items, 'subject')]);
            $current = array_column($items, 'hash', 'subject');

            foreach ($this->answerRows((int) $row->id) as $answer) {
                if (($current[$answer->subject] ?? null) !== $answer->item_hash && $this->reviewOf((int) $answer->id) === null && !$this->hasEvent((int) $answer->id, 'outdated')) {
                    $this->event($db, (int) $row->id, (int) $answer->id, 'outdated', $revision, $actor, 'The owner changed the question.');
                }
            }
        });

        return $revision;
    }

    /**
     * What the owner shares, as the accountant will see it, with the hash that share() takes.
     *
     * @return array<string, mixed>
     */
    public function preview(string $id): array
    {
        $row = $this->row($id);

        return $this->view($this->asShared($row)) + ['hash' => (string) $row->items_hash, 'state' => $this->state($row), 'connection_id' => (string) $row->connection_id,
            'environment' => (string) $row->environment, 'recipient_user_id' => (int) $row->recipient_user_id, 'recipient' => (string) $row->recipient_name];
    }

    /**
     * A draft with its questions as share() would store them: an earlier version keyed a checkbox's choices by their
     * shown names, and the hash does not tell the two apart. Only read; a draft share() would refuse stays as stored.
     */
    private function asShared(object $row): object
    {
        if ($row->state !== self::DRAFT || ($connection = $this->liveConnection($row)) === null) {
            return $row;
        }

        try {
            $items = $this->items($connection, array_column(json_decode((string) $row->items, true, 64, JSON_THROW_ON_ERROR), 'subject'));
        } catch (QuestionnaireException) {
            return $row;
        }

        $effective = $row->effective_on === null ? null : EffectiveDate::on((string) $row->effective_on, (string) $row->time_zone);

        if (hash_equals((string) $row->items_hash, self::hash($items, $effective))) {
            $row = clone $row;
            $row->items = json_encode($items, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        }

        return $row;
    }

    /**
     * Shares exactly the previewed draft with its recipient until the end of a day (UTC), and records for each
     * question that it was put to the accountant.
     *
     * @param ?string $expiresOn the last day (Y-m-d); null or empty: {@see DEFAULT_DAYS} from today
     * @param ?string $reason null when none was given
     * @throws QuestionnaireException STALE when the draft or what it shows changed since the preview
     */
    public function share(string $id, string $hash, ?string $expiresOn, string $actor, ?string $reason = null): void
    {
        $row = $this->row($id);

        if ($row->state !== self::DRAFT) {
            throw new QuestionnaireException(QuestionnaireException::INVALID, $row->state === self::SHARED ? 'The request is shared already.' : 'The request was revoked: draft a new one.');
        }

        $connection = $this->liveConnection($row) ?? throw new QuestionnaireException(QuestionnaireException::CLOSED, 'The connection of this request is gone or is another one now.');
        $items = json_decode((string) $row->items, true, 64, JSON_THROW_ON_ERROR);
        $effective = $row->effective_on === null ? null : EffectiveDate::on((string) $row->effective_on, (string) $row->time_zone);

        $current = $this->items($connection, array_column($items, 'subject'));

        // What the owner previewed must be what is shared, and must still be what the setup checks and settings say.
        if (!hash_equals((string) $row->items_hash, $hash) || self::hash($current, $effective) !== $hash) {
            throw new QuestionnaireException(QuestionnaireException::STALE, 'The questions or what they show changed since the preview: preview them again.');
        }

        $today = Carbon::now()->utc();
        $expiresOn = ($expiresOn ?? '') === '' ? self::day(self::DEFAULT_DAYS) : $expiresOn;

        if (!DocumentDates::date($expiresOn) || $expiresOn < self::day(0) || $expiresOn > self::day(self::MAX_DAYS)) {
            throw new QuestionnaireException(QuestionnaireException::INVALID, 'The request ends on a day (Y-m-d) from today to ' . self::MAX_DAYS . ' days ahead.');
        }

        $this->db()->transaction(function (DbConnection $db) use ($row, $current, $expiresOn, $actor, $today, $reason) {
            // Equal hashes, so the same questions: stored as built now, which brings a draft of an earlier version up to date.
            $updated = $db->table(self::TABLE)->where('id', $row->id)->where('revision', $row->revision)->where('state', self::DRAFT)
                ->update(['state' => self::SHARED, 'items' => json_encode($current, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                    'expires_at' => Carbon::parse($expiresOn . ' 23:59:59.999', 'UTC'), 'shared_at' => $today, 'updated_at' => $today]);

            if ($updated !== 1) {
                throw new QuestionnaireException(QuestionnaireException::STALE, 'Somebody changed the request meanwhile: read it again.');
            }

            $this->event($db, (int) $row->id, null, 'shared', (int) $row->revision, $actor, $this->reason($reason), ['expires_on' => $expiresOn]);
        });

        $notes = $this->app->make(AdviceNotes::class);

        $written = [];

        foreach ($items as $item) {
            $id = null;
            $notes->record($item['subject'], (string) $row->connection_id, AdviceNotes::ASKED, $actor, adviser: (string) $row->recipient_name, role: (string) $item['role'],
                topic: (string) $item['topic'], id: $id);

            if ($id !== null) {
                $written[(string) $item['subject']] = $id;
            }
        }

        // Closing the request withdraws only the waiting records it wrote, not a question recorded separately later.
        $this->db()->table(self::EVENTS)->where('questionnaire_id', $row->id)->whereNull('answer_id')->where('event', 'shared')->where('revision', $row->revision)
            ->update(['data' => json_encode(['expires_on' => $expiresOn, 'asked_notes' => $written], JSON_THROW_ON_ERROR)]);
    }

    /** A day (UTC) counted from today, as share() counts the last day of a request. */
    public static function day(int $ahead): string
    {
        return Carbon::now()->utc()->addDays($ahead)->format('Y-m-d');
    }

    /**
     * Ends the access of the recipient at once. Answers received before stay for review; questions nobody answered no
     * longer wait for this accountant.
     */
    public function revoke(string $id, string $actor, string $reason): void
    {
        $row = $this->row($id);
        $reason = $this->reason($reason) ?? throw new QuestionnaireException(QuestionnaireException::INVALID, 'Say why the request is revoked.');

        if ($row->state === self::REVOKED) {
            return;
        }

        $this->db()->transaction(function (DbConnection $db) use ($row, $actor, $reason) {
            $db->table(self::TABLE)->where('id', $row->id)->update(['state' => self::REVOKED, 'updated_at' => Carbon::now()->utc()]);
            $this->event($db, (int) $row->id, null, 'revoked', (int) $row->revision, $actor, $reason);
            // With the revocation, or a stop in between would leave the questions waiting for good.
            $this->closeAsked($row, $actor, 'The request to the accountant was revoked.');
        });
    }

    /**
     * Records that shared requests ran past their last day, once per revision, and lets their unanswered questions stop
     * waiting for the accountant. Expiry itself is read from the date: this only moves the advice records. Safe to run
     * twice at once.
     *
     * @return int how many requests it closed now
     */
    public function closeExpired(string $actor = 'console'): int
    {
        if (!$this->installed()) {
            return 0;
        }

        $closed = 0;

        $open = $this->db()->table(self::TABLE)->where('state', self::SHARED)->where('expires_at', '<', Carbon::now()->utc())
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from(self::EVENTS)->whereColumn(self::EVENTS . '.questionnaire_id', self::TABLE . '.id')
                ->whereNull(self::EVENTS . '.answer_id')->where(self::EVENTS . '.event', self::EXPIRED)->whereColumn(self::EVENTS . '.revision', self::TABLE . '.revision'));

        foreach ($open->orderBy('id')->limit(200)->get([self::TABLE . '.*']) as $row) {
            $now = $this->db()->transaction(function (DbConnection $db) use ($row, $actor) {
                $current = $this->locked($db, (int) $row->id);

                if ($this->state($current) !== self::EXPIRED || $db->table(self::EVENTS)->where('questionnaire_id', $row->id)->whereNull('answer_id')->where('event', self::EXPIRED)
                    ->where('revision', $current->revision)->exists()) {
                    return null;
                }

                $this->event($db, (int) $row->id, null, self::EXPIRED, (int) $current->revision, $actor);
                $this->closeAsked($current, $actor, 'The request to the accountant expired.');

                return true;
            });

            $closed += $now === true ? 1 : 0;
        }

        return $closed;
    }

    /**
     * The shared questions for review away from the site, as the accountant sees them. Only what the owner shared.
     *
     * @return array<string, mixed>
     */
    public function export(string $id, string $actor): array
    {
        $row = $this->row($id);

        if ($row->state !== self::SHARED) {
            throw new QuestionnaireException(QuestionnaireException::INVALID, 'Only a shared request is exported: preview and share it first.');
        }

        $this->db()->transaction(fn (DbConnection $db) => $this->event($db, (int) $row->id, null, 'exported', (int) $row->revision, $actor));

        return $this->view($row);
    }

    /**
     * The request as its recipient reads it.
     *
     * @return array<string, mixed>
     * @throws QuestionnaireException NOT_FOUND for anybody but the recipient, CLOSED when it cannot be answered now
     */
    public function open(string $id, int $userId): array
    {
        $row = $this->forRecipient($id, $userId);
        $this->db()->transaction(fn (DbConnection $db) => $this->event($db, (int) $row->id, null, 'opened', (int) $row->revision, 'manager:' . $userId));
        $mine = [];

        foreach ($this->answers($id) as $answer) {
            // The answers come newest first: an older one never replaces the current submission.
            if ($answer['source'] === self::ACCOUNTANT && $answer['revision'] === (int) $row->revision) {
                $mine[$answer['subject']] ??= ['answer' => $answer['id'], 'status' => $answer['status'], 'explanation' => $answer['explanation'],
                    'proposed' => $answer['proposed'], 'answered_on' => $answer['answered_on']];
            }
        }

        return $this->view($row) + ['answers' => $mine];
    }

    /**
     * The recipient's answer to one question of the revision they read. It changes no setting and no advice record.
     *
     * @param bool $proposes whether a value is proposed; $value is that value
     * @return array{answer: int, duplicate: bool}
     * @throws QuestionnaireException NOT_FOUND, CLOSED, STALE for another revision, OUTDATED, INVALID
     */
    public function answer(string $id, int $userId, int $revision, string $subject, string $explanation, bool $proposes = false, mixed $value = null): array
    {
        $row = $this->forRecipient($id, $userId);

        return $this->store($row, $revision, $subject, self::ACCOUNTANT, $userId, (string) $row->recipient_name, Carbon::now()->utc()->format('Y-m-d'), $explanation,
            $proposes, $value, null, 'manager:' . $userId);
    }

    /**
     * Advice the owner received away from the site (by mail, on paper), entered against a shared question. It is told
     * apart from an answer of the recipient everywhere.
     *
     * @return array{answer: int, duplicate: bool}
     */
    public function recordOffline(string $id, string $actor, int $revision, string $subject, string $respondent, string $answeredOn, string $explanation, bool $proposes = false,
        mixed $value = null, ?string $evidence = null): array
    {
        $row = $this->row($id);

        // An edit returns a shared request to a draft whose new questions nobody was shown yet.
        if (!$this->db()->table(self::EVENTS)->where('questionnaire_id', $row->id)->whereNull('answer_id')->where('event', 'shared')->where('revision', $revision)->exists()) {
            throw new QuestionnaireException(QuestionnaireException::INVALID, 'Share or export the questions before recording advice on them.');
        }

        if (trim($respondent) === '') {
            throw new QuestionnaireException(QuestionnaireException::INVALID, 'Say who gave the advice.');
        }

        if (!DocumentDates::date($answeredOn) || $answeredOn > Carbon::now()->utc()->format('Y-m-d')) {
            throw new QuestionnaireException(QuestionnaireException::INVALID, 'Give the day the advice was given (Y-m-d), not in the future.');
        }

        $evidence = $evidence === null || trim($evidence) === '' ? null : mb_substr(SecretMask::redact(trim($evidence), 500), 0, 500);

        return $this->store($row, $revision, $subject, self::OWNER, null, mb_substr(SecretMask::redact(trim($respondent), 191), 0, 191), $answeredOn, $explanation, $proposes,
            $value, $evidence, $actor);
    }

    /**
     * Every answer of a request with where it stands, the newest first. For those who manage aFina.
     *
     * @return list<array<string, mixed>>
     */
    public function answers(string $id): array
    {
        $row = $this->row($id);
        $items = array_column(json_decode((string) $row->items, true, 64, JSON_THROW_ON_ERROR), null, 'subject');
        $connection = $this->liveConnection($row);
        $newest = [];
        $out = [];

        foreach ($this->answerRows((int) $row->id) as $answer) {
            $status = $this->status($row, $answer, $items, $connection, $newest);
            $newest[$answer->subject] ??= true;
            $out[] = [
                'id' => (int) $answer->id,
                'subject' => (string) $answer->subject,
                'revision' => (int) $answer->revision,
                'source' => (string) $answer->source,
                'respondent' => (string) $answer->respondent,
                // Whose answer it is: this account cannot review it.
                'respondent_user_id' => self::respondentOf($row, $answer),
                'answered_on' => (string) $answer->answered_on,
                'explanation' => (string) $answer->explanation,
                'proposes' => $answer->proposed !== null,
                'proposed' => $answer->proposed === null ? null : json_decode((string) $answer->proposed, true)['value'] ?? null,
                'evidence' => $answer->evidence === null ? null : (string) $answer->evidence,
                'actor' => (string) $answer->actor,
                'status' => $status,
                'review' => $review = $this->reviewOf((int) $answer->id),
                'hold' => $this->holdOf($row, $answer),
                'undone' => $this->undoneOf((int) $answer->id),
                'disagreed' => $this->hasEvent((int) $answer->id, self::DISAGREED),
                // A change for the answer that landed after a review that applied nothing: it can be undone.
                'late_change' => $review !== null && in_array($review['status'], [self::ACCEPTED, self::REJECTED], true) ? $this->changeOf($row, (int) $answer->id)?->id : null,
            ];
        }

        return $out;
    }

    /**
     * The hold of an acceptance that was not finished: when accepting again is possible (UTC) and whether the setting
     * changed already, so that accepting again only records the decision.
     *
     * @return ?array{until: string, active: bool, changed: bool, change: ?int}
     */
    private function holdOf(object $row, object $answer): ?array
    {
        if ($this->reviewOf((int) $answer->id) !== null || ($claim = $this->pendingClaim((int) $answer->id)) === null) {
            return null;
        }

        $until = Carbon::parse((string) $claim->created_at, 'UTC')->addSeconds(self::CLAIM_SECONDS);
        $change = $this->changeOf($row, (int) $answer->id);

        return ['until' => $until->toIso8601String(), 'active' => $until->isFuture(), 'changed' => $change !== null, 'change' => $change?->id];
    }

    /** @return list<array<string, mixed>> what happened to a request, the oldest first */
    public function events(string $id): array
    {
        $row = $this->row($id);

        return array_map(static fn (object $e) => [
            'event' => (string) $e->event, 'answer' => $e->answer_id === null ? null : (int) $e->answer_id, 'revision' => (int) $e->revision, 'actor' => (string) $e->actor,
            'reason' => $e->reason === null ? null : (string) $e->reason, 'data' => $e->data === null ? [] : json_decode((string) $e->data, true), 'at' => (string) $e->created_at,
        ], $this->db()->table(self::EVENTS)->where('questionnaire_id', $row->id)->orderBy('id')->get()->all());
    }

    /**
     * The settings preview of applying an answer: null when the answer proposes no value, or the question is no
     * stored setting of the connection. Writes nothing.
     */
    public function previewAnswer(int $answerId): ?SettingPreview
    {
        [$row, $answer] = $this->answerOf($answerId);
        $proposal = $this->proposal($row, $answer);

        return $proposal === null ? null : $this->app->make(SettingChanges::class)->preview([$proposal], $this->effectiveOf($row));
    }

    /**
     * Whether this actor could review the answer now, refused exactly as accept() would refuse. Writes nothing.
     *
     * @return bool true when an earlier acceptance changed the setting already: accepting again only records it
     * @throws QuestionnaireException
     */
    public function checkReview(int $answerId, string $actor): bool
    {
        return $this->reviewable($answerId, $actor, false)[3] !== null;
    }

    /**
     * Accepts an answer after review. With the token of {@see previewAnswer()} the proposed value is applied through
     * the settings history with the reason (applied, or planned while the request's date lies ahead); without it the
     * advice is recorded and no setting changes. Either way the decision is recorded as advised in the advice notes.
     *
     * @param ?string $reason null: the owner chose to give none, which is stored as none; blank text is refused
     * @return array{status: string, change: ?int} status: accepted, applied or planned
     * @throws QuestionnaireException OUTDATED, INVALID; SettingException from the settings history, nothing recorded then
     */
    public function accept(int $answerId, string $actor, ?string $reason, ?string $token = null): array
    {
        [$row, $answer, $claim, $change] = $this->reviewable($answerId, $actor);
        $reason = $this->reviewReason($reason, 'Say why the answer is accepted.');

        if ($change === null && $token !== null) {
            $proposal = $this->proposal($row, $answer) ?? throw new QuestionnaireException(QuestionnaireException::INVALID, 'This answer proposes no value of a setting to apply.');
            // Settings change outside transactions: the claim keeps other reviews out until the decision is recorded.
            $claim = $this->claim($row, $answerId, $actor, $claim);

            try {
                $change = $this->app->make(SettingChanges::class)->apply([$proposal], $token, $actor, self::changeReason($row, $answerId) . $reason, $this->effectiveOf($row));
            } catch (\Throwable $e) {
                $this->release($row, $answerId, $actor, $claim);

                throw $e;
            }
        }

        $status = $change === null ? self::ACCEPTED : ($change->status === SettingChange::APPLIED ? self::APPLIED : self::PLANNED);
        $item = array_column(json_decode((string) $row->items, true, 64, JSON_THROW_ON_ERROR), null, 'subject')[$answer->subject];
        // A planned value is not the setting yet: pinning today's value would call the advice due once the plan applies.
        $fingerprint = $status === self::PLANNED ? null : $this->board()->fingerprint((string) $answer->subject, (string) $row->connection_id);
        $notes = $this->app->make(AdviceNotes::class);
        $evidence = $this->evidence();
        $live = $this->liveConnection($row);
        $setting = ['fingerprint' => $fingerprint] + ($live === null ? [] : $evidence->settingOf((string) $answer->subject, $live));
        $basis = $evidence->ofSource(DecisionEvidence::SOURCE_ANSWER, (string) $answer->id, $answer->source === self::ACCOUNTANT ? DecisionEvidence::RESPONSE : DecisionEvidence::OFFLINE);

        // The review and the advice note are recorded together, or neither is and the answer can be accepted again.
        $this->review($row, $answerId, $claim, function (DbConnection $db, object $current) use ($row, $answer, $item, $status, $change, $actor, $reason, $fingerprint, $notes,
            $evidence, $setting, $basis) {
            $noteId = null;
            $notes->record((string) $answer->subject, (string) $row->connection_id, AdviceNotes::ADVISED, $actor, (string) $answer->answered_on,
                (string) $answer->respondent, (string) $answer->explanation, self::adviceEvidence($row, $answer),
                role: (string) $item['role'], topic: (string) $item['topic'], fingerprint: $fingerprint, id: $noteId);
            // The undo withdraws exactly this statement, and only while it is still the newest.
            $this->event($db, (int) $row->id, (int) $answer->id, $status, (int) $current->revision, $actor, $reason,
                ($change === null ? [] : ['change' => $change->id]) + ['advice_note' => $noteId]);
            $common = $this->scopeOf($row) + $setting + ['role' => DecisionEvidence::roleOf($actor), 'actor' => $actor, 'subject' => (string) $answer->subject,
                'reason' => $reason, 'source_type' => DecisionEvidence::SOURCE_ANSWER, 'source_id' => (string) $answer->id];
            $confirmation = $evidence->append($db, $common + ['kind' => DecisionEvidence::CONFIRMATION, 'outcome' => self::ACCEPTED, 'basis_id' => $basis],
                DecisionEvidence::SOURCE_ANSWER . ':' . $answer->id . ':confirmation');

            if ($change !== null) {
                $evidence->append($db, $common + ['kind' => DecisionEvidence::ACTIVATION, 'outcome' => $status, 'change_id' => $change->id, 'basis_id' => $confirmation],
                    DecisionEvidence::SOURCE_ANSWER . ':' . $answer->id . ':activation');
            }
        });

        return ['status' => $status, 'change' => $change?->id];
    }

    /**
     * Turns an answer down. The question stays open.
     *
     * @param ?string $reason as for {@see accept()}
     */
    public function reject(int $answerId, string $actor, ?string $reason): void
    {
        [$row, $answer, $claim, $change] = $this->reviewable($answerId, $actor);

        if ($change !== null) {
            throw new QuestionnaireException(QuestionnaireException::INVALID, 'Accepting this answer changed the setting already, so it cannot be turned down: accept it again to finish the review, which only records the existing acceptance and applies nothing new. Undoing the setting is a separate setting change: undo the answer once it is accepted.',
                'questionnaire_reject_applied');
        }

        $reason = $this->reviewReason($reason, 'Say why the answer is turned down.');
        $evidence = $this->evidence();
        $basis = $evidence->ofSource(DecisionEvidence::SOURCE_ANSWER, (string) $answer->id, $answer->source === self::ACCOUNTANT ? DecisionEvidence::RESPONSE : DecisionEvidence::OFFLINE);
        $this->review($row, $answerId, $claim, function (DbConnection $db, object $current) use ($row, $answer, $actor, $reason, $evidence, $basis): void {
            $this->event($db, (int) $row->id, (int) $answer->id, self::REJECTED, (int) $current->revision, $actor, $reason);
            $evidence->append($db, $this->scopeOf($row) + ['kind' => DecisionEvidence::DECISION, 'outcome' => DecisionEvidence::DECLINED,
                'role' => DecisionEvidence::roleOf($actor), 'actor' => $actor, 'subject' => (string) $answer->subject, 'reason' => $reason, 'basis_id' => $basis,
                'source_type' => DecisionEvidence::SOURCE_ANSWER, 'source_id' => (string) $answer->id], DecisionEvidence::SOURCE_ANSWER . ':' . $answer->id . ':declined');
        });
    }

    /**
     * What undoing an accepted answer would do, with the token that undo() takes. Writes nothing.
     *
     * - `revert`: the change is in force; the preview of {@see SettingChanges::revert()} gives the settings the values
     *   they had before it, as a new version. When a setting was changed again since, `blocked` says so and `later`
     *   names that change: there is no token then, because an undo never overwrites a later edit.
     * - `cancel`: the change waits for its date or for a review; undoing cancels it and nothing is applied.
     * - `record`: the change was taken back already (reverted elsewhere, cancelled, or by an undo that stopped half way);
     *   undoing only records it.
     *
     * @return array{mode: string, change: int, status: string, token: ?string, preview: ?SettingPreview, proposals: list<SettingProposal>,
     *         later: ?array{change: ?int, revision: ?int, actor: ?string, at: ?string}, blocked: ?string, revert: ?int}
     * @throws QuestionnaireException INVALID when the answer changed no setting, is not reviewed yet or was undone already
     */
    public function undoPreview(int $answerId): array
    {
        if ($this->undoneOf($answerId) !== null) {
            throw new QuestionnaireException(QuestionnaireException::INVALID, 'This answer was undone already.');
        }

        [$row, $answer, $change] = $this->undoable($answerId);
        $plan = $this->undoPlan($row, $answer, $change);

        return ['mode' => $plan['mode'], 'change' => $change->id, 'status' => $change->status, 'token' => $plan['token'], 'preview' => $plan['preview'],
            'proposals' => $plan['proposals'], 'later' => $plan['later'], 'blocked' => $plan['later'] === null ? null : self::editedLater($plan['later'])->getMessage(),
            'revert' => $plan['revert']?->id];
    }

    /**
     * Takes back the setting change an accepted answer made, as previewed by undoPreview(): a change in force is
     * reverted with `reverts`, a planned one is cancelled. Then the answer counts as undone, its advice record is
     * withdrawn and the decision evidence withdraws the confirmation and the activation, all in one transaction. The same
     * call again changes nothing; an undo that stopped after the setting changed is finished by calling it again.
     *
     * @return array{status: string, mode: string, change: int, revert: ?int, duplicate: bool}
     * @throws QuestionnaireException EDITED_LATER, STALE, INVALID; SettingException from the settings history, nothing recorded then
     */
    public function undo(int $answerId, string $token, string $actor, string $reason): array
    {
        $reason = $this->reason($reason) ?? throw new QuestionnaireException(QuestionnaireException::INVALID, 'Say why the answer is undone.');

        if (($done = $this->undoneOf($answerId)) !== null) {
            return $done + ['duplicate' => true];
        }

        [$row, $answer, $change] = $this->undoable($answerId);
        $plan = $this->undoPlan($row, $answer, $change);
        $revert = $plan['revert'];

        if ($plan['later'] !== null) {
            throw self::editedLater($plan['later']);
        }

        // Settings change outside transactions; what is left after a stop is found again by undoPlan().
        if ($plan['mode'] === self::UNDO_CANCEL) {
            if (!hash_equals((string) $plan['token'], $token)) {
                throw new QuestionnaireException(QuestionnaireException::STALE, 'The planned change moved since the undo was previewed: preview it again.');
            }

            try {
                $this->app->make(SettingChanges::class)->cancel($change->id, $actor, self::undoReason($row, $answerId) . $reason);
            } catch (SettingException $e) {
                throw $e->reason === SettingException::NOT_FOUND
                    ? new QuestionnaireException(QuestionnaireException::STALE, 'The planned change was applied or closed meanwhile: preview the undo again.') : $e;
            }
        } elseif ($plan['mode'] === self::UNDO_REVERT) {
            $revert = $this->app->make(SettingChanges::class)->apply($plan['proposals'], $token, $actor, self::undoReason($row, $answerId) . $reason, null, $change->id);
        }

        $how = $revert !== null ? self::UNDO_REVERT : self::UNDO_CANCEL;
        $evidence = $this->evidence();
        // Read before the withdrawal is appended: it is of the same kind.
        $activation = $evidence->ofSource(DecisionEvidence::SOURCE_ANSWER, (string) $answer->id, DecisionEvidence::ACTIVATION);
        $confirmation = $evidence->ofSource(DecisionEvidence::SOURCE_ANSWER, (string) $answer->id, DecisionEvidence::CONFIRMATION, self::ACCEPTED);
        $live = $this->liveConnection($row);
        $setting = $live === null ? [] : $evidence->settingOf((string) $answer->subject, $live);

        return $this->db()->transaction(function (DbConnection $db) use ($row, $answer, $answerId, $change, $revert, $how, $actor, $reason, $evidence, $activation, $confirmation, $setting) {
            $current = $this->locked($db, (int) $row->id);

            if (($done = $this->undoneOf($answerId)) !== null) {
                return $done + ['duplicate' => true];
            }

            $withdrawn = $this->withdrawAdvice($row, $answer, $actor, $reason);
            $this->event($db, (int) $row->id, $answerId, self::UNDONE, (int) $current->revision, $actor, $reason,
                ['change' => $change->id, 'revert' => $revert?->id, 'mode' => $how, 'advice' => $withdrawn ? 'withdrawn' : 'kept']);
            $common = $this->scopeOf($row) + $setting + ['outcome' => DecisionEvidence::WITHDRAWN, 'role' => DecisionEvidence::roleOf($actor), 'actor' => $actor,
                'subject' => (string) $answer->subject, 'reason' => $reason, 'source_type' => DecisionEvidence::SOURCE_ANSWER, 'source_id' => (string) $answer->id];

            // A change that landed after another review was never confirmed.
            if ($confirmation !== null) {
                $evidence->append($db, $common + ['kind' => DecisionEvidence::CONFIRMATION, 'prior_id' => $confirmation, 'relation' => DecisionEvidence::WITHDRAWS],
                    DecisionEvidence::SOURCE_ANSWER . ':' . $answer->id . ':confirmation_undone');
            }

            $evidence->append($db, $common + ['kind' => DecisionEvidence::ACTIVATION, 'change_id' => $revert?->id ?? $change->id, 'prior_id' => $activation,
                'relation' => $activation === null ? null : DecisionEvidence::WITHDRAWS], DecisionEvidence::SOURCE_ANSWER . ':' . $answer->id . ':undone');

            return ['status' => self::UNDONE, 'mode' => $how, 'change' => $change->id, 'revert' => $revert?->id, 'duplicate' => false];
        });
    }

    /**
     * Flags that a manager disagrees with an accepted answer, with the reason. It is no reversal: no setting, review or
     * advice record changes and the answer stays accepted; undo() is what takes a value back.
     *
     * @return array{status: string, duplicate: bool}
     */
    public function disagree(int $answerId, string $actor, string $reason): array
    {
        [$row, $answer] = $this->answerOf($answerId);
        $reason = $this->reason($reason) ?? throw new QuestionnaireException(QuestionnaireException::INVALID, 'Say why you disagree.');
        $review = $this->reviewOf($answerId);

        if ($review === null || !in_array($review['status'], [self::ACCEPTED, self::APPLIED, self::PLANNED], true)) {
            throw new QuestionnaireException(QuestionnaireException::INVALID, 'Only an accepted answer can be flagged as one you disagree with.');
        }

        $evidence = $this->evidence();
        // The acceptance itself, also when an undo withdrew it since.
        $basis = $evidence->ofSource(DecisionEvidence::SOURCE_ANSWER, (string) $answer->id, DecisionEvidence::CONFIRMATION, self::ACCEPTED);

        return $this->db()->transaction(function (DbConnection $db) use ($row, $answer, $answerId, $actor, $reason, $evidence, $basis) {
            $current = $this->locked($db, (int) $row->id);

            if ($this->hasEvent($answerId, self::DISAGREED)) {
                return ['status' => self::DISAGREED, 'duplicate' => true];
            }

            $this->event($db, (int) $row->id, $answerId, self::DISAGREED, (int) $current->revision, $actor, $reason);
            // It relies on the acceptance and names no earlier record, so nothing reads as amended or withdrawn.
            $evidence->append($db, $this->scopeOf($row) + ['kind' => DecisionEvidence::DECISION, 'outcome' => DecisionEvidence::DISAGREED, 'role' => DecisionEvidence::roleOf($actor),
                'actor' => $actor, 'subject' => (string) $answer->subject, 'reason' => $reason, 'basis_id' => $basis, 'source_type' => DecisionEvidence::SOURCE_ANSWER,
                'source_id' => (string) $answer->id], DecisionEvidence::SOURCE_ANSWER . ':' . $answer->id . ':disagreed');

            return ['status' => self::DISAGREED, 'duplicate' => false];
        });
    }

    /** @return array{0: object, 1: object, 2: SettingChange} the request, the answer and the change its acceptance made, read now */
    private function undoable(int $answerId): array
    {
        [$row, $answer] = $this->answerOf($answerId);
        $review = $this->reviewOf($answerId);

        if ($review === null) {
            throw new QuestionnaireException(QuestionnaireException::INVALID, $this->pendingClaim($answerId) !== null
                ? 'This answer is still being accepted: accept it again to finish the review, then undo it.' : 'Only an accepted answer that changed a setting can be undone.');
        }

        // An acceptance records its change. One that landed after another review (a worker that outlived its hold) is
        // found by its reason, so that it can be taken back too.
        $id = $review['change'] ?? $this->changeOf($row, $answerId)?->id;
        $change = $id === null ? null : $this->history()->change((int) $id);

        if ($change === null) {
            throw new QuestionnaireException(QuestionnaireException::INVALID, 'Accepting this answer changed no setting, so there is nothing to undo. To record that you disagree with it, flag it instead.');
        }

        return [$row, $answer, $change];
    }

    /**
     * @return array{mode: string, token: ?string, preview: ?SettingPreview, proposals: list<SettingProposal>, later: ?array, revert: ?SettingChange}
     */
    private function undoPlan(object $row, object $answer, SettingChange $change): array
    {
        $plan = ['token' => null, 'preview' => null, 'proposals' => [], 'later' => null, 'revert' => $this->revertOf($change->id)];

        if ($plan['revert'] !== null || $change->status === SettingChange::CANCELLED) {
            return ['mode' => self::UNDO_RECORD, 'token' => self::undoToken(self::UNDO_RECORD, $change)] + $plan;
        }

        if ($change->status !== SettingChange::APPLIED) {
            return ['mode' => self::UNDO_CANCEL, 'token' => self::undoToken(self::UNDO_CANCEL, $change)] + $plan;
        }

        if (($later = $this->laterEdit($change)) !== null) {
            return ['mode' => self::UNDO_REVERT, 'later' => $later] + $plan;
        }

        $changes = $this->app->make(SettingChanges::class);
        $proposals = $changes->revert($change->id);
        $preview = $changes->preview($proposals);

        // Changed past aFina and not recorded yet: reverting would overwrite that too.
        if (array_filter($preview->items, static fn ($item) => $item->outside) !== []) {
            return ['mode' => self::UNDO_REVERT, 'later' => ['change' => null, 'revision' => null, 'actor' => null, 'at' => null]] + $plan;
        }

        return ['mode' => self::UNDO_REVERT, 'token' => $preview->token, 'preview' => $preview, 'proposals' => $proposals] + $plan;
    }

    /**
     * A recorded change of a setting the acceptance changed that came after it: reverting would overwrite it. Reverting
     * restores a whole connection setting, so an edit of any of its fields counts.
     *
     * @return ?array{change: ?int, revision: ?int, actor: ?string, at: ?string}
     */
    private function laterEdit(SettingChange $change): ?array
    {
        $history = $this->history();

        foreach ($history->revisionsOf($change->id) as $revision) {
            $latest = $history->latest($revision->key);

            if ($latest !== null && $latest->changeId !== $change->id) {
                return ['change' => $latest->changeId, 'revision' => $latest->revision, 'actor' => $history->change($latest->changeId)?->actor,
                    'at' => $latest->inForceAt->format(DATE_ATOM)];
            }
        }

        return null;
    }

    /** @param array{change: ?int} $later */
    private static function editedLater(array $later): QuestionnaireException
    {
        $which = $later['change'] === null ? 'outside aFina' : 'by change ' . $later['change'];

        return new QuestionnaireException(QuestionnaireException::EDITED_LATER, "The setting was changed again after this acceptance ({$which}). Undoing would overwrite that edit, so nothing changes: the later value is kept. Change the setting itself in the settings history if needed, or flag that you disagree with the answer.",
            'questionnaire_undo_edited_later', ['which' => $which]);
    }

    /** The change in force that took back a change, made by an undo or in the settings history. */
    private function revertOf(int $changeId): ?SettingChange
    {
        $found = $this->db()->table('afina_setting_changes')->where('reverts_id', $changeId)->where('status', SettingChange::APPLIED)->orderByDesc('id')->first();

        return $found === null ? null : SettingChange::fromRow($found);
    }

    /**
     * Withdraws the advice record of an acceptance that applied or planned the value, while it is still the newest
     * statement about the decision: a later statement stands.
     */
    private function withdrawAdvice(object $row, object $answer, string $actor, string $reason): bool
    {
        $review = $this->reviewOf((int) $answer->id);
        $notes = $this->app->make(AdviceNotes::class);
        $last = $notes->history((string) $answer->subject, (string) $row->connection_id)[0] ?? null;

        if ($review === null || !in_array($review['status'], [self::APPLIED, self::PLANNED], true) || $last === null || !in_array($last->state, ['owner_reported', 'confirmed'], true)) {
            return false;
        }

        $noteId = $review['legacy'] ? $this->legacyAdviceNote($row, $answer, $review['at'], $notes) : $review['advice_note'];

        if ($noteId === null || (int) $last->id !== $noteId) {
            return false;
        }

        try {
            return $notes->record((string) $answer->subject, (string) $row->connection_id, AdviceNotes::WITHDRAW, $actor, note: 'Undone: ' . $reason) !== null;
        } catch (SetupException) {
            return false;
        }
    }

    /**
     * The advice record an acceptance wrote before its review event named it: the oldest statement since the acceptance
     * that says what the acceptance recorded. Null when the acceptance found the same statement standing and wrote none.
     */
    private function legacyAdviceNote(object $row, object $answer, string $at, AdviceNotes $notes): ?int
    {
        $text = static fn (?string $v) => $v === null || trim($v) === '' ? null : mb_substr(SecretMask::redact(trim($v), 500), 0, 500);
        [$note, $evidence, $since] = [$text((string) $answer->explanation), $text(self::adviceEvidence($row, $answer)), Carbon::parse($at, 'UTC')];

        foreach (array_reverse($notes->history((string) $answer->subject, (string) $row->connection_id)) as $n) {
            if (in_array($n->state, ['owner_reported', 'confirmed'], true) && Carbon::parse((string) $n->created_at, 'UTC')->gte($since)
                && (string) $n->on_date === (string) $answer->answered_on && $n->note === $note && $n->evidence === $evidence) {
                return (int) $n->id;
            }
        }

        return null;
    }

    private static function adviceEvidence(object $row, object $answer): ?string
    {
        return $answer->source === self::ACCOUNTANT ? 'aFina questionnaire ' . $row->public_id . ', answer ' . $answer->id : ($answer->evidence === null ? null : (string) $answer->evidence);
    }

    /** @return ?array{status: string, mode: string, change: int, revert: ?int} */
    private function undoneOf(int $answerId): ?array
    {
        $e = $this->installed() ? $this->db()->table(self::EVENTS)->where('answer_id', $answerId)->where('event', self::UNDONE)->orderBy('id')->first() : null;
        $data = $e === null || $e->data === null ? [] : json_decode((string) $e->data, true);

        return $e === null ? null : ['status' => self::UNDONE, 'mode' => (string) ($data['mode'] ?? ''), 'change' => (int) ($data['change'] ?? 0),
            'revert' => isset($data['revert']) ? (int) $data['revert'] : null];
    }

    private static function undoToken(string $mode, SettingChange $change): string
    {
        return hash('sha256', $mode . ':' . $change->id . ':' . $change->status);
    }

    private static function undoReason(object $row, int $answerId): string
    {
        // Never the prefix of changeReason(): changeOf() would take the undo for the acceptance.
        return 'Advice undo ' . $row->public_id . '#' . $answerId . ': ';
    }

    private function history(): SettingHistory
    {
        return $this->app->make(SettingHistory::class);
    }

    /**
     * The requests, the newest first, without their questions. `answers` counts all answers received and those that
     * wait for review now.
     *
     * @return list<array<string, mixed>>
     */
    public function list(?string $connectionId = null): array
    {
        if (!$this->installed()) {
            return [];
        }

        $q = $this->db()->table(self::TABLE)->orderByDesc('id')->limit(200);

        if ($connectionId !== null) {
            $q->where('connection_id', $connectionId);
        }

        $rows = $q->get()->all();
        $ids = array_map(static fn (object $row) => (int) $row->id, $rows);
        $received = $this->db()->table(self::ANSWERS)->whereIn('questionnaire_id', $ids)->groupBy('questionnaire_id')->selectRaw('questionnaire_id, count(*) as n')->pluck('n', 'questionnaire_id');
        $reviewed = $this->db()->table(self::EVENTS)->whereIn('questionnaire_id', $ids)->whereIn('event', self::REVIEWS)->groupBy('questionnaire_id')
            ->selectRaw('questionnaire_id, count(distinct answer_id) as n')->pluck('n', 'questionnaire_id');
        // Where an answer stands takes a look at the setting: only asked where one is not reviewed.
        $waiting = fn (object $row): int => (int) ($received[$row->id] ?? 0) === (int) ($reviewed[$row->id] ?? 0) ? 0
            : count(array_filter($this->answers((string) $row->public_id), static fn (array $a) => $a['status'] === self::SUBMITTED));

        return array_map(fn (object $row) => ['id' => (string) $row->public_id, 'connection_id' => (string) $row->connection_id, 'environment' => (string) $row->environment,
            'recipient_user_id' => (int) $row->recipient_user_id, 'recipient' => (string) $row->recipient_name, 'state' => $this->state($row), 'revision' => (int) $row->revision,
            'questions' => count(json_decode((string) $row->items, true) ?: []), 'expires_at' => $row->expires_at === null ? null : (string) $row->expires_at,
            'answers' => ['received' => (int) ($received[$row->id] ?? 0), 'waiting' => $waiting($row)]], $rows);
    }

    /** The recipient of a request, for the screen that checks the signed-in account. Null for none. */
    public function recipientOf(string $id): ?int
    {
        $row = $this->installed() && preg_match('/^[a-f0-9]{24}$/D', $id) === 1 ? $this->db()->table(self::TABLE)->where('public_id', $id)->first() : null;

        return $row === null ? null : (int) $row->recipient_user_id;
    }

    /** @return array{answer: int, duplicate: bool} */
    private function store(object $row, int $revision, string $subject, string $source, ?int $userId, string $respondent, string $answeredOn, string $explanation, bool $proposes,
        mixed $value, ?string $evidence, string $actor): array
    {
        if ($revision !== (int) $row->revision) {
            throw new QuestionnaireException(QuestionnaireException::STALE, 'The owner changed the questions since you read them: read them again.');
        }

        $items = array_column(json_decode((string) $row->items, true, 64, JSON_THROW_ON_ERROR), null, 'subject');
        $item = $items[$subject] ?? throw new QuestionnaireException(QuestionnaireException::NOT_FOUND, 'This request has no such question.');
        $connection = $this->liveConnection($row) ?? throw new QuestionnaireException(QuestionnaireException::CLOSED, 'The connection of this request is gone or is another one now.');

        if (!hash_equals((string) $item['pin'], $this->pin($subject, $connection) ?? '')) {
            throw new QuestionnaireException(QuestionnaireException::OUTDATED, 'The setting or the question changed since it was asked: the owner has to ask again.');
        }

        $explanation = mb_substr(SecretMask::redact(trim($explanation), 2000), 0, 2000);

        if ($explanation === '') {
            throw new QuestionnaireException(QuestionnaireException::INVALID, 'Explain the answer.');
        }

        $proposed = null;

        if ($proposes) {
            if ($item['choices'] !== [] && !array_key_exists(is_bool($value) ? (int) $value : (is_scalar($value) ? (string) $value : ''), $item['choices'])) {
                throw new QuestionnaireException(QuestionnaireException::INVALID, 'Choose one of the values the question offers.');
            }

            $proposed = json_encode(['value' => $value], JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);

            if ($proposed === false || strlen($proposed) > self::MAX_VALUE_BYTES) {
                throw new QuestionnaireException(QuestionnaireException::INVALID, 'The proposed value is too long or cannot be stored.');
            }
        }

        $answer = [
            'questionnaire_id' => (int) $row->id, 'revision' => $revision, 'subject' => $subject, 'item_hash' => (string) $item['hash'], 'source' => $source,
            'respondent_user_id' => $userId, 'respondent' => $respondent, 'answered_on' => $answeredOn, 'explanation' => $explanation, 'proposed' => $proposed,
            'evidence' => $evidence, 'actor' => mb_substr($actor, 0, 64),
        ];
        $content = hash('sha256', json_encode(array_values($answer), JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
        // The key also names the answer it follows: the same content is a retry only of the newest answer to the
        // question, and a new submission after another answer (A, B, then A again).
        $last = $this->db()->table(self::ANSWERS)->where('questionnaire_id', $row->id)->where('subject', $subject)->orderByDesc('id')->limit(2)->get(['id', 'submission_key'])->all();

        if ($last !== [] && hash_equals((string) $last[0]->submission_key, self::submissionKey($content, isset($last[1]) ? (int) $last[1]->id : 0))) {
            return ['answer' => (int) $last[0]->id, 'duplicate' => true];
        }

        $answer['submission_key'] = self::submissionKey($content, $last === [] ? 0 : (int) $last[0]->id);
        $evidence = $this->evidence();
        $setting = $evidence->settingOf($subject, $connection);
        // A new answer to the question replaces the newest one, also in the evidence.
        $replaced = $last === [] ? null : ($evidence->ofSource(DecisionEvidence::SOURCE_ANSWER, (string) $last[0]->id, DecisionEvidence::RESPONSE)
            ?? $evidence->ofSource(DecisionEvidence::SOURCE_ANSWER, (string) $last[0]->id, DecisionEvidence::OFFLINE));
        $choice = $proposes ? ['value' => is_string($value) ? SecretMask::redact($value, 300) : (is_array($value) ? SecretMask::tree($value, [], 300) : $value)] : null;

        try {
            $answerId = $this->db()->transaction(function (DbConnection $db) use ($answer, $row, $revision, $actor, $source, $subject, $evidence, $setting, $choice, $replaced) {
                // A revocation or an edit that came after the request was read wins.
                $current = $this->locked($db, (int) $row->id);

                if ($source === self::ACCOUNTANT) {
                    $this->answerable($current);
                }

                if ((int) $current->revision !== $revision) {
                    throw new QuestionnaireException(QuestionnaireException::STALE, 'The owner changed the questions since you read them: read them again.');
                }

                $answerId = (int) $db->table(self::ANSWERS)->insertGetId($answer + ['created_at' => Carbon::now()->utc()]);
                $this->event($db, (int) $row->id, $answerId, 'answered', $revision, $actor, null, ['source' => $source, 'subject' => $subject]);
                // The adviser's own answer and advice the owner reports are told apart here too; neither text is copied.
                $evidence->append($db, $this->scopeOf($row) + $setting + [
                    'kind' => $source === self::ACCOUNTANT ? DecisionEvidence::RESPONSE : DecisionEvidence::OFFLINE, 'outcome' => $choice === null ? 'answered' : 'proposed',
                    'role' => $source === self::ACCOUNTANT ? DecisionEvidence::ADVISER : DecisionEvidence::roleOf($actor), 'actor' => $actor, 'subject' => $subject,
                    'choice' => $choice, 'source_type' => DecisionEvidence::SOURCE_ANSWER, 'source_id' => (string) $answerId,
                    'prior_id' => $replaced, 'relation' => $replaced === null ? null : DecisionEvidence::REPLACES,
                ], DecisionEvidence::SOURCE_ANSWER . ':' . $answerId);

                return $answerId;
            });
        } catch (UniqueConstraintViolationException) {
            return ['answer' => (int) $this->db()->table(self::ANSWERS)->where('submission_key', $answer['submission_key'])->value('id'), 'duplicate' => true];
        }

        return ['answer' => $answerId, 'duplicate' => false];
    }

    /**
     * @return array{0: object, 1: object, 2: ?object, 3: ?SettingChange} the request, an answer that can be reviewed now,
     *         the claim of an acceptance that stopped half way and the setting change it made
     */
    private function reviewable(int $answerId, string $actor, bool $record = true): array
    {
        [$row, $answer] = $this->answerOf($answerId);

        if (self::userOf($actor) !== null && self::userOf($actor) === self::respondentOf($row, $answer)) {
            throw new QuestionnaireException(QuestionnaireException::OWN_ANSWER, 'This is your own answer, or advice entered for a request to you, so you cannot review it: another person who manages aFina accepts it or turns it down.',
                'questionnaire_own_answer');
        }

        $claim = $this->reviewOf($answerId) === null ? $this->pendingClaim($answerId) : null;

        if ($claim !== null) {
            $until = Carbon::parse((string) $claim->created_at, 'UTC')->addSeconds(self::CLAIM_SECONDS);

            if ($until->isFuture()) {
                throw self::held($until, $this->changeOf($row, $answerId) !== null);
            }

            // The change moved the value the answer is checked against: what is left is recording the decision.
            if (($change = $this->changeOf($row, $answerId)) !== null) {
                return [$row, $answer, $claim, $change];
            }
        }

        $status = $this->statusOf($row, $answerId);

        if ($status === self::OUTDATED) {
            if ($record && !$this->hasEvent($answerId, 'outdated')) {
                $this->db()->transaction(fn (DbConnection $db) => $this->event($db, (int) $row->id, $answerId, 'outdated', (int) $row->revision, $actor,
                    'The setting or the question changed since it was answered.'));
            }

            throw new QuestionnaireException(QuestionnaireException::OUTDATED, 'The setting or the question changed since it was answered: the answer no longer fits.');
        }

        self::awaitingReview($status);

        return [$row, $answer, $claim, null];
    }

    /** The manager account behind an actor, whatever the channel (`manager:7`, `mcp:7`); null for none. */
    private static function userOf(string $actor): ?int
    {
        return preg_match('/:([1-9]\d*)$/D', $actor, $m) === 1 ? (int) $m[1] : null;
    }

    /** The account whose answer it is. Advice entered from outside aFina names no account: it counts as the recipient's. */
    private static function respondentOf(object $row, object $answer): int
    {
        return (int) ($answer->respondent_user_id ?? $row->recipient_user_id);
    }

    /** Another acceptance holds the answer until $until: when accepting again is possible, and what it does then. */
    private static function held(Carbon $until, bool $changed): QuestionnaireException
    {
        $time = $until->copy()->utc()->format('H:i');

        return $changed
            ? new QuestionnaireException(QuestionnaireException::INVALID, "Somebody is accepting this answer now, and the setting has changed already. Accept it again after {$time} UTC: that only finishes the existing acceptance with the change already made and applies nothing new.",
                'questionnaire_held_changed', ['time' => $time, 'until' => $until->copy()->utc()->toIso8601String()])
            : new QuestionnaireException(QuestionnaireException::INVALID, "Somebody is accepting this answer now, and the setting has not changed yet. Accept it again after {$time} UTC: if that acceptance changed the setting by then, accepting again only finishes it; otherwise it starts anew.",
                'questionnaire_held', ['time' => $time, 'until' => $until->copy()->utc()->toIso8601String()]);
    }

    private function statusOf(object $row, int $answerId): ?string
    {
        $status = null;

        foreach ($this->answers((string) $row->public_id) as $a) {
            $status = $a['id'] === $answerId ? $a['status'] : $status;
        }

        return $status;
    }

    /** @throws QuestionnaireException unless the answer still waits for review */
    private static function awaitingReview(?string $status): void
    {
        if ($status === self::OUTDATED) {
            throw new QuestionnaireException(QuestionnaireException::OUTDATED, 'The setting or the question changed since it was answered: the answer no longer fits.');
        }

        if ($status !== self::SUBMITTED) {
            throw new QuestionnaireException(QuestionnaireException::INVALID, $status === self::SUPERSEDED ? 'A newer answer to this question replaces this one.' : 'This answer was reviewed already.');
        }
    }

    /**
     * Records a review once: under the lock of the request, no other review and no acceptance in progress but the one
     * held may stand.
     *
     * @param callable(DbConnection, object): void $write gets the request as it is now
     */
    private function review(object $row, int $answerId, ?object $held, callable $write): void
    {
        $this->db()->transaction(function (DbConnection $db) use ($row, $answerId, $held, $write) {
            $current = $this->recheck($db, $row, $answerId, $held);
            $write($db, $current);
        });
    }

    /** @return object the claim, see {@see CLAIM} */
    private function claim(object $row, int $answerId, string $actor, ?object $held): object
    {
        return $this->db()->transaction(function (DbConnection $db) use ($row, $answerId, $actor, $held) {
            $current = $this->recheck($db, $row, $answerId, $held);
            $id = $this->event($db, (int) $row->id, $answerId, self::CLAIM, (int) $current->revision, $actor);

            return $db->table(self::EVENTS)->where('id', $id)->first();
        });
    }

    /** Lets the answer go after applying failed, unless somebody took it over or a change for it landed. Best effort. */
    private function release(object $row, int $answerId, string $actor, object $claim): void
    {
        try {
            $this->db()->transaction(function (DbConnection $db) use ($row, $answerId, $actor, $claim) {
                $this->locked($db, (int) $row->id);

                if ($this->pendingClaim($answerId)?->id == $claim->id && $this->changeOf($row, $answerId) === null) {
                    $this->event($db, (int) $row->id, $answerId, self::RELEASE, (int) $row->revision, $actor);
                }
            });
        } catch (\Throwable) {
            // The claim then runs out by itself.
        }
    }

    private function recheck(DbConnection $db, object $row, int $answerId, ?object $held): object
    {
        $current = $this->locked($db, (int) $row->id);

        if ($this->reviewOf($answerId) !== null) {
            throw new QuestionnaireException(QuestionnaireException::INVALID, 'This answer was reviewed already.');
        }

        $pending = $this->pendingClaim($answerId);

        if ($pending !== null && $pending->id != $held?->id) {
            throw self::held(Carbon::parse((string) $pending->created_at, 'UTC')->addSeconds(self::CLAIM_SECONDS), $this->changeOf($row, $answerId) !== null);
        }

        // An edit or a newer answer that landed since the answer was checked wins.
        self::awaitingReview($this->statusOf($current, $answerId));

        return $current;
    }

    /** The newest claim of an answer when it was not let go. */
    private function pendingClaim(int $answerId): ?object
    {
        $e = $this->db()->table(self::EVENTS)->where('answer_id', $answerId)->whereIn('event', [self::CLAIM, self::RELEASE])->orderByDesc('id')->first();

        return $e !== null && $e->event === self::CLAIM ? $e : null;
    }

    /** The setting change an acceptance of the answer made, found by the reason it was given: stored without the last space when the owner gave none. */
    private function changeOf(object $row, int $answerId): ?SettingChange
    {
        $found = $this->db()->table('afina_setting_changes')->where('reason', 'like', rtrim(self::changeReason($row, $answerId)) . '%')
            ->where('status', '!=', SettingChange::CANCELLED)->orderByDesc('id')->first();

        return $found === null ? null : SettingChange::fromRow($found);
    }

    private static function changeReason(object $row, int $answerId): string
    {
        return 'Advice ' . $row->public_id . '#' . $answerId . ': ';
    }

    /** @return array{0: object, 1: object} */
    private function answerOf(int $answerId): array
    {
        $answer = $this->installed() ? $this->db()->table(self::ANSWERS)->where('id', $answerId)->first() : null;
        $row = $answer === null ? null : $this->db()->table(self::TABLE)->where('id', $answer->questionnaire_id)->first();

        if ($answer === null || $row === null) {
            throw new QuestionnaireException(QuestionnaireException::NOT_FOUND, 'No such answer.');
        }

        return [$row, $answer];
    }

    /**
     * Where an answer stands. A review is final; otherwise an answer to a question that changed, or to a setting whose
     * value moved, is outdated, and an older answer to the same question is superseded.
     *
     * @param array<string, array<string, mixed>> $items of the current revision, by subject
     * @param array<string, true> $newest subjects with a newer answer that counts
     */
    private function status(object $row, object $answer, array $items, ?Connection $connection, array $newest): string
    {
        if ($this->hasEvent((int) $answer->id, self::UNDONE)) {
            return self::UNDONE;
        }

        if (($review = $this->reviewOf((int) $answer->id)) !== null) {
            return $review['status'];
        }

        // An acceptance stopped after it changed the setting: accepting the answer again finishes it.
        if ($this->pendingClaim((int) $answer->id) !== null && $this->changeOf($row, (int) $answer->id) !== null) {
            return self::SUBMITTED;
        }

        $item = $items[$answer->subject] ?? null;

        if ($item === null || $item['hash'] !== $answer->item_hash || $connection === null || !hash_equals((string) $item['pin'], $this->pin((string) $answer->subject, $connection) ?? '')) {
            return self::OUTDATED;
        }

        return isset($newest[$answer->subject]) ? self::SUPERSEDED : self::SUBMITTED;
    }

    /** @return ?array{status: string, actor: string, reason: ?string, change: ?int, advice_note: ?int, legacy: bool, at: string} */
    private function reviewOf(int $answerId): ?array
    {
        $e = $this->db()->table(self::EVENTS)->where('answer_id', $answerId)->whereIn('event', self::REVIEWS)->orderBy('id')->first();

        $data = $e === null || $e->data === null ? [] : json_decode((string) $e->data, true);

        return $e === null ? null : ['status' => (string) $e->event, 'actor' => (string) $e->actor, 'reason' => $e->reason === null ? null : (string) $e->reason,
            'change' => $data['change'] ?? null, 'advice_note' => isset($data['advice_note']) ? (int) $data['advice_note'] : null,
            // Written before review events named the advice record (key absent, not null).
            'legacy' => !array_key_exists('advice_note', $data), 'at' => (string) $e->created_at];
    }

    private function hasEvent(int $answerId, string $event): bool
    {
        return $this->db()->table(self::EVENTS)->where('answer_id', $answerId)->where('event', $event)->exists();
    }

    /** @return list<object> the newest first */
    private function answerRows(int $pk): array
    {
        return $this->db()->table(self::ANSWERS)->where('questionnaire_id', $pk)->orderByDesc('id')->get()->all();
    }

    /** The proposal that gives a connection field the answered value; null when there is none to apply. */
    private function proposal(object $row, object $answer): ?SettingProposal
    {
        $id = SettingId::parse((string) $answer->subject);
        $connection = $this->liveConnection($row);

        if ($answer->proposed === null || $id->kind !== SettingId::CONNECTION || $connection === null) {
            return null;
        }

        $config = $connection->config();
        Arr::set($config, $id->key, json_decode((string) $answer->proposed, true)['value'] ?? null);

        return new SettingProposal(ConnectionSettingKind::key($connection), $config);
    }

    /**
     * The request for its recipient, open now. Anybody else is told it does not exist.
     */
    private function forRecipient(string $id, int $userId): object
    {
        $row = $this->installed() && preg_match('/^[a-f0-9]{24}$/D', $id) === 1 ? $this->db()->table(self::TABLE)->where('public_id', $id)->first() : null;

        if ($row === null || $userId <= 0 || (int) $row->recipient_user_id !== $userId) {
            throw new QuestionnaireException(QuestionnaireException::NOT_FOUND, 'No such request.');
        }

        $this->answerable($row);

        return $row;
    }

    /** Whether the recipient can read and answer the request now. */
    private function answerable(object $row): void
    {
        $message = match ($this->state($row)) {
            self::DRAFT => $row->shared_at === null ? null : 'The owner is changing these questions. They will share them again.',
            self::REVOKED => 'The owner revoked this request.',
            self::EXPIRED => 'This request has expired.',
            default => $this->liveConnection($row) === null ? 'This request no longer applies.' : '',
        };

        if ($message === null) {
            throw new QuestionnaireException(QuestionnaireException::NOT_FOUND, 'No such request.');
        }

        if ($message !== '') {
            throw new QuestionnaireException(QuestionnaireException::CLOSED, $message);
        }
    }

    /** The request, read again under a lock: whatever changed it since it was read decides first. */
    private function locked(DbConnection $db, int $pk): object
    {
        return $db->table(self::TABLE)->where('id', $pk)->lockForUpdate()->first() ?? throw new QuestionnaireException(QuestionnaireException::NOT_FOUND, 'No such request.');
    }

    /**
     * Lets the questions of a closed request that nobody answered stop waiting for its accountant: their "asked" record
     * is withdrawn while it is still the newest statement and no other open request asks them.
     */
    private function closeAsked(object $row, string $actor, string $why): void
    {
        if ($row->shared_at === null) {
            return;
        }

        $notes = $this->app->make(AdviceNotes::class);
        $answered = array_flip(array_map(static fn (object $a) => (string) $a->subject, $this->answerRows((int) $row->id)));

        foreach (json_decode((string) $row->items, true, 64, JSON_THROW_ON_ERROR) as $item) {
            $subject = (string) $item['subject'];
            $last = isset($answered[$subject]) ? null : ($notes->history($subject, (string) $row->connection_id)[0] ?? null);

            if ($last === null || $last->state !== 'awaiting_response' || !$this->askedBy($row, $subject, $last) || $this->askedElsewhere($row, $subject)) {
                continue;
            }

            try {
                $notes->record($subject, (string) $row->connection_id, AdviceNotes::WITHDRAW, $actor, note: $why);
            } catch (SetupException) {
                // Nothing left to withdraw.
            }
        }
    }

    /** Whether a request of this connection wrote this "waiting" record: the one that closes last may not be the one that wrote the newest record. */
    private function askedBy(object $row, string $subject, object $record): bool
    {
        foreach ($this->db()->table(self::TABLE)->where('connection_id', $row->connection_id)->whereNotNull('shared_at')->get() as $request) {
            foreach ($this->db()->table(self::EVENTS)->where('questionnaire_id', $request->id)->whereNull('answer_id')->where('event', 'shared')->pluck('data') as $data) {
                if ((json_decode((string) $data, true)['asked_notes'][$subject] ?? null) === (int) $record->id) {
                    return true;
                }
            }
        }

        return false;
    }

    /** Whether another request that is open now asks the same question of the same connection. */
    private function askedElsewhere(object $row, string $subject): bool
    {
        foreach ($this->db()->table(self::TABLE)->where('connection_id', $row->connection_id)->where('id', '!=', $row->id)->where('state', self::SHARED)->get() as $other) {
            if ($this->state($other) === self::SHARED && in_array($subject, array_column(json_decode((string) $other->items, true) ?: [], 'subject'), true)) {
                return true;
            }
        }

        return false;
    }

    private function row(string $id): object
    {
        $row = $this->installed() && preg_match('/^[a-f0-9]{24}$/D', $id) === 1 ? $this->db()->table(self::TABLE)->where('public_id', $id)->first() : null;

        return $row ?? throw new QuestionnaireException(QuestionnaireException::NOT_FOUND, 'No such request.');
    }

    private function state(object $row): string
    {
        return $row->state === self::SHARED && $row->expires_at !== null && Carbon::now()->utc()->greaterThan(Carbon::parse((string) $row->expires_at, 'UTC'))
            ? self::EXPIRED : (string) $row->state;
    }

    /** @return array<string, mixed> what the recipient sees: the questions as shared, no ids of anything else */
    private function view(object $row): array
    {
        $items = json_decode((string) $row->items, true, 64, JSON_THROW_ON_ERROR);

        return [
            'id' => (string) $row->public_id,
            'revision' => (int) $row->revision,
            'effective' => $row->effective_on === null ? null : ['date' => (string) $row->effective_on, 'time_zone' => (string) $row->time_zone],
            'expires_at' => $row->expires_at === null ? null : (string) $row->expires_at,
            'questions' => array_map(static fn (array $item) => array_diff_key($item, ['pin' => 0, 'hash' => 0]), $items),
        ];
    }

    /**
     * The questions as they read now: only decisions the setup checks list as open for this connection, with their
     * help, the choices and examples, and the current value of a connection field with secrets masked.
     *
     * @param list<string> $subjects
     * @return list<array<string, mixed>>
     */
    private function items(Connection $connection, array $subjects): array
    {
        $subjects = array_values(array_unique(array_map('strval', $subjects)));
        sort($subjects);

        if ($subjects === []) {
            throw new QuestionnaireException(QuestionnaireException::INVALID, 'Choose at least one question.');
        }

        $questions = $this->board()->questions();
        $helps = $this->app->make(SettingHelps::class);
        $items = [];

        foreach ($subjects as $subject) {
            $question = $questions[AdviceNotes::key($subject, $connection->id())] ?? null;

            // Only open decisions of this very connection: no other setting, connection or business.
            if ($question === null) {
                throw new QuestionnaireException(QuestionnaireException::NOT_FOUND, "{$subject} is no open question of this connection.");
            }

            // Rendered now, in the owner's language, so that the export reads without the site and the hash covers the text.
            $help = $helps->view($subject) ?? [];
            $id = SettingId::parse($subject);
            $item = [
                'subject' => $subject,
                'role' => $question['role'] instanceof SetupRole ? $question['role']->value : (string) $question['role'],
                'topic' => (string) $question['topic'],
                'params' => array_map('strval', $question['params']),
                'label' => $helps->label($subject),
                'help' => array_intersect_key($help, array_flip(['question', 'why', 'advice', 'consequences', 'later', 'examples'])),
                'choices' => array_column($help['choices'] ?? [], 'text', 'value'),
                'current' => $id->kind === SettingId::CONNECTION ? self::masked($id->key, Arr::get($connection->config(), $id->key)) : null,
                'pin' => $this->pin($subject, $connection) ?? '',
            ];
            // Hashed with a checkbox still keyed by its shown names, as earlier versions stored it: their drafts and answers stay current.
            $item['hash'] = hash('sha256', json_encode($item, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
            // Offered by the value an answer proposes: a checkbox by 1 and 0, with its name in the text.
            $stores = array_column($help['choices'] ?? [], 'stores');

            if ($stores !== []) {
                $item['choices'] = array_combine($stores, array_map(static fn (array $c) => $c['value'] . ': ' . $c['text'], $help['choices']));
            }

            $items[] = $item;
        }

        return $items;
    }

    /**
     * What shows that the question still reads as it did: the question as the setup checks list it, with the
     * fingerprint of a connection field's value. Null when it is no longer listed.
     */
    private function pin(string $subject, Connection $connection): ?string
    {
        $board = $this->board();
        $question = $board->questions()[AdviceNotes::key($subject, $connection->id())] ?? null;

        return $question === null ? null : hash('sha256', json_encode([$subject, $question['topic'], $question['params'], $board->fingerprint($subject, $connection->id())],
            JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
    }

    /** A value of a setting as it may be shown, secrets masked. $field is its name or the setting id. */
    public static function masked(string $field, mixed $value): mixed
    {
        return match (true) {
            SecretMask::isSecretName((string) preg_replace('/^.*\./', '', $field)) => $value === null || $value === '' ? '' : SecretMask::MASK,
            is_array($value) => SecretMask::tree($value, [], 300),
            is_string($value) => SecretMask::redact($value, 300),
            default => $value,
        };
    }

    private static function submissionKey(string $content, int $previous): string
    {
        return hash('sha256', $content . ':' . $previous);
    }

    /** @param list<array<string, mixed>> $items */
    private static function hash(array $items, ?EffectiveDate $effective): string
    {
        return hash('sha256', json_encode([array_column($items, 'hash'), $effective?->date, $effective?->timeZone], JSON_THROW_ON_ERROR));
    }

    /** The connection of a request while it is the one drafted for: the same environment and business. */
    private function liveConnection(object $row): ?Connection
    {
        try {
            $connection = $this->app->make(ConnectionRepository::class)->get((string) $row->connection_id);
        } catch (\Throwable) {
            return null;
        }

        $account = $connection->accountKeyProvisional() ? '' : $connection->accountKey();

        return $connection->environment() !== $row->environment || ($row->account_key !== '' && $account !== $row->account_key) ? null : $connection;
    }

    private function connectionOf(string $connectionId): Connection
    {
        try {
            return $this->app->make(ConnectionRepository::class)->get($connectionId);
        } catch (\Throwable) {
            throw new QuestionnaireException(QuestionnaireException::NOT_FOUND, 'No such connection.');
        }
    }

    private function effective(?string $date, ?string $timeZone): ?EffectiveDate
    {
        if (($date ?? '') === '') {
            return null;
        }

        try {
            return EffectiveDate::on((string) $date, (string) $timeZone);
        } catch (SettingException $e) {
            throw new QuestionnaireException(QuestionnaireException::INVALID, $e->getMessage());
        }
    }

    /** The planned date of the request while it lies ahead; a date that has begun means at once. */
    private function effectiveOf(object $row): ?EffectiveDate
    {
        $effective = $row->effective_on === null ? null : EffectiveDate::on((string) $row->effective_on, (string) $row->time_zone);

        return $effective !== null && $effective->at > new \DateTimeImmutable(Carbon::now()->utc()->format('Y-m-d H:i:s.u'), new \DateTimeZone('UTC')) ? $effective : null;
    }

    /** @throws QuestionnaireException when text was asked for and is blank; null means the owner gave none */
    private function reviewReason(?string $reason, string $missing): ?string
    {
        return $reason === null ? null : ($this->reason($reason) ?? throw new QuestionnaireException(QuestionnaireException::INVALID, $missing));
    }

    private function reason(?string $reason): ?string
    {
        $reason = $reason === null ? '' : trim($reason);

        return $reason === '' ? null : mb_substr(SecretMask::redact($reason, 500), 0, 500);
    }

    /** @param array<string, mixed> $data */
    private function event(DbConnection $db, int $pk, ?int $answerId, string $event, int $revision, string $actor, ?string $reason = null, array $data = []): int
    {
        return (int) $db->table(self::EVENTS)->insertGetId(['questionnaire_id' => $pk, 'answer_id' => $answerId, 'event' => $event, 'revision' => $revision, 'actor' => mb_substr($actor, 0, 64),
            'reason' => $reason, 'data' => $data === [] ? null : json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), 'created_at' => Carbon::now()->utc()]);
    }

    private function evidence(): DecisionEvidence
    {
        return $this->app->bound(DecisionEvidence::class) ? $this->app->make(DecisionEvidence::class) : new DecisionEvidence($this->app, $this->connection);
    }

    /** @return array{connection_id: string, environment: string, account_key: string} the business a request was drafted for */
    private function scopeOf(object $row): array
    {
        return ['connection_id' => (string) $row->connection_id, 'environment' => (string) $row->environment, 'account_key' => (string) $row->account_key];
    }

    private function board(): AdviceBoard
    {
        return $this->app->bound(AdviceBoard::class) ? $this->app->make(AdviceBoard::class) : new AdviceBoard($this->app);
    }

    private function db(): DbConnection
    {
        return DB::connection($this->connection);
    }
}
