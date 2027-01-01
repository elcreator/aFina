<?php

namespace Elcreator\aFina\Admin;

use Elcreator\aFina\Advice\QuestionnaireException;
use Elcreator\aFina\Advice\Questionnaires;
use Elcreator\aFina\Security\CryptException;
use Elcreator\aFina\Security\Permissions;
use Elcreator\aFina\Settings\SettingException;
use Elcreator\aFina\Security\SecretMask;
use Illuminate\Contracts\Container\Container;

/**
 * Who may do what with questions for an accountant. Asking, reviewing and applying need `afina_manage`; answering
 * needs `afina_advice_answer` and being the named recipient, read from the signed-in manager and never from the
 * arguments. The answer permission grants nothing else of aFina, and managing grants no answering in somebody's name.
 */
final class QuestionnaireAdmin
{
    /** English of the lang/en texts below, used when no translation is loaded. */
    private const UNDO_REVERT = 'Undoing puts the values from before the acceptance back as a new version in the settings history. The accepted version stays in the history.';
    private const UNDO_CANCEL = 'The value is planned and not applied yet: undoing cancels the planned change, and nothing is applied.';
    private const UNDO_RECORD = 'The change is taken back already: undoing only records that the answer is undone.';
    private const NOT_REVERSAL = 'Recorded that you disagree. This is not a reversal: no setting changed and the answer stays accepted. To take the value back, undo the answer.';

    public function __construct(private Container $app, private Access $access, private ?WriteGate $gate = null)
    {
    }

    /** @param array<string, mixed> $a connection, recipient_user_id, recipient, subjects, effective_on, time_zone, reason (optional) */
    public function draft(array $a): array
    {
        $this->manage(true);

        // An answer of one's own would pass for an accountant's.
        if ((int) ($a['recipient_user_id'] ?? 0) === $this->access->userId) {
            throw AdminFailure::invalid('recipient_user_id', 'Ask the accountant through their own manager account, not yours.');
        }

        return ['id' => $this->guard(fn (Questionnaires $q) => $q->draft(self::text($a, 'connection', 36), (int) ($a['recipient_user_id'] ?? 0), self::text($a, 'recipient', 191),
            self::subjects($a), $this->access->actorId(), self::text($a, 'effective_on', 10) ?: null, self::text($a, 'time_zone', 64) ?: null, self::text($a, 'reason', 500) ?: null))];
    }

    /** @param array<string, mixed> $a id, subjects, reason, effective_on, time_zone */
    public function edit(array $a): array
    {
        $this->manage(true);

        return ['revision' => $this->guard(fn (Questionnaires $q) => $q->edit(self::text($a, 'id', 24), self::subjects($a), $this->access->actorId(),
            self::text($a, 'reason', 500) ?: null, self::text($a, 'effective_on', 10) ?: null, self::text($a, 'time_zone', 64) ?: null))];
    }

    /**
     * The requests, optionally of one connection or environment, with what the forms need. Those who only view aFina
     * get no names: like the explanations they are personal data of the adviser.
     *
     * @param array<string, mixed> $a connection, environment
     * @return array{installed: bool, can_manage: bool, requests: list<array<string, mixed>>, today: string, default_day: string, last_day: string}
     */
    public function list(array $a): array
    {
        $this->access->require(Permissions::VIEW);
        $manages = $this->access->can(Permissions::MANAGE);
        $requests = $this->requests($a);

        return [
            'installed' => $this->guard(fn (Questionnaires $q) => $q->installed()),
            'can_manage' => $manages,
            'requests' => array_map(static fn (array $r) => $manages ? $r : array_diff_key($r, ['recipient' => 0, 'recipient_user_id' => 0]), $requests),
            'today' => Questionnaires::day(0),
            'default_day' => Questionnaires::day(Questionnaires::DEFAULT_DAYS),
            'last_day' => Questionnaires::day(Questionnaires::MAX_DAYS),
        ];
    }

    /**
     * One request for the screen: the questions as the accountant sees them, the answers with what can be done with
     * each, and the event log. An answer that waits and proposes a setting value carries the preview of applying it, one
     * whose acceptance changed a setting the preview of undoing it.
     * Those who only view aFina get the states without names, values, explanations, reasons and actors. Writes nothing.
     *
     * @param array<string, mixed> $a id
     * @return array<string, mixed>
     */
    public function show(array $a): array
    {
        $this->access->require(Permissions::VIEW);
        $id = self::text($a, 'id', 24);
        $manages = $this->access->can(Permissions::MANAGE);
        [$request, $answers, $events] = $this->guard(static fn (Questionnaires $q) => [$q->preview($id), $q->answers($id), $q->events($id)]);
        $shared = array_filter($events, static fn (array $e) => $e['event'] === Questionnaires::SHARED && $e['revision'] === $request['revision']) !== [];

        if (!$manages) {
            $keep = static fn (array $row, array $keys) => array_intersect_key($row, array_flip($keys));
            $request['questions'] = array_map(static fn (array $q) => array_diff_key($q, ['current' => 0]), $request['questions']);

            return ['can_manage' => false, 'can_offline' => false,
                'answers' => array_map(static fn (array $row) => $keep($row, ['id', 'subject', 'revision', 'source', 'answered_on', 'proposes', 'status']), $answers),
                'events' => array_map(static fn (array $row) => $keep($row, ['event', 'answer', 'revision', 'at']), $events)]
                + array_diff_key($request, ['recipient' => 0, 'recipient_user_id' => 0, 'hash' => 0]);
        }

        foreach ($answers as $i => $answer) {
            $waits = $answer['status'] === Questionnaires::SUBMITTED;
            $own = $answer['respondent_user_id'] === $this->access->userId;
            $held = $answer['hold']['active'] ?? false;
            // The setting changed already: accepting again only records the acceptance.
            $finish = $answer['hold']['changed'] ?? false;
            $review = $waits && !$own && !$held;
            $reviewed = $answer['review']['status'] ?? null;
            $stands = $reviewed !== null && $answer['undone'] === null;
            // After an undo there is nothing left to disagree with.
            $disagree = $stands && $reviewed !== Questionnaires::REJECTED && !$answer['disagreed'];
            $changed = $stands && ($answer['review']['change'] ?? $answer['late_change']) !== null;
            $answers[$i] = ['proposed' => Questionnaires::masked($answer['subject'], $answer['proposed']), 'own' => $own && $waits, 'can_accept' => $review, 'can_reject' => $review && !$finish,
                'can_disagree' => $disagree]
                + ($changed ? $this->shownUndo($answer['id']) : ['undo' => null, 'undo_error' => null])
                + $answer + ($review && !$finish && $answer['proposes'] ? $this->shownPreview($answer['id']) : ['preview' => null, 'preview_error' => null]);
        }

        return ['can_manage' => true, 'can_offline' => $shared && in_array($request['state'], [Questionnaires::SHARED, Questionnaires::EXPIRED], true),
            'answers' => $answers, 'events' => $events] + $request;
    }

    /** What the accountant will see, with the hash to share it. */
    public function preview(array $a): array
    {
        $this->manage(false);

        return $this->guard(fn (Questionnaires $q) => $q->preview(self::text($a, 'id', 24)) + ['answers' => $q->answers(self::text($a, 'id', 24)), 'events' => $q->events(self::text($a, 'id', 24))]);
    }

    /** @param array<string, mixed> $a id, hash, expires_on (left out: 30 days from today), reason (optional) */
    public function share(array $a): array
    {
        $this->manage(true);
        $this->guard(fn (Questionnaires $q) => $q->share(self::text($a, 'id', 24), self::text($a, 'hash', 64), self::text($a, 'expires_on', 10), $this->access->actorId(), self::text($a, 'reason', 500) ?: null));

        return ['shared' => true];
    }

    /** @param array<string, mixed> $a id, reason */
    public function revoke(array $a): array
    {
        $this->manage(true);
        $this->guard(fn (Questionnaires $q) => $q->revoke(self::text($a, 'id', 24), $this->access->actorId(), self::text($a, 'reason', 500)));

        return ['revoked' => true];
    }

    public function export(array $a): array
    {
        $this->manage(false);

        return $this->guard(fn (Questionnaires $q) => $q->export(self::text($a, 'id', 24), $this->access->actorId()));
    }

    /** @param array<string, mixed> $a id, revision, subject, respondent, answered_on, explanation, value (present when one is proposed), json (the value is JSON text), evidence */
    public function recordOffline(array $a): array
    {
        $this->manage(true);

        if (filter_var($a['json'] ?? false, FILTER_VALIDATE_BOOLEAN) && is_string($a['value'] ?? null)) {
            try {
                $a['value'] = json_decode($a['value'], true, 32, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                throw AdminFailure::invalid('value', 'With json=true the value is valid JSON text.');
            }
        }

        return $this->guard(fn (Questionnaires $q) => $q->recordOffline(self::text($a, 'id', 24), $this->access->actorId(), (int) ($a['revision'] ?? 0), self::text($a, 'subject', 320),
            self::text($a, 'respondent', 191), self::text($a, 'answered_on', 10), self::text($a, 'explanation', 2000), array_key_exists('value', $a), $a['value'] ?? null,
            self::text($a, 'evidence', 500) ?: null));
    }

    /** The settings preview of an answer; `preview` is null when it proposes no setting value. */
    public function previewAnswer(array $a): array
    {
        $this->manage(false);

        return ['preview' => $this->guard(fn (Questionnaires $q) => $q->previewAnswer((int) ($a['answer'] ?? 0))?->toArray())];
    }

    /**
     * @param array<string, mixed> $a answer, reason, token (to apply the previewed value; left out to accept the advice
     *        only), apply (true: refused without the token, so that a lost token never reads as advice only)
     */
    public function accept(array $a): array
    {
        $this->manage(true);

        if (filter_var($a['apply'] ?? false, FILTER_VALIDATE_BOOLEAN) && self::text($a, 'token', 200) === '') {
            throw AdminFailure::invalid('token', 'Applying the value needs the token of its preview: look at the preview again.');
        }

        return $this->guard(fn (Questionnaires $q) => $q->accept((int) ($a['answer'] ?? 0), $this->access->actorId(), $this->reviewReason($a),
            self::text($a, 'token', 200) ?: null));
    }

    /** @param array<string, mixed> $a answer, reason */
    public function reject(array $a): array
    {
        $this->manage(true);
        $this->guard(fn (Questionnaires $q) => $q->reject((int) ($a['answer'] ?? 0), $this->access->actorId(), $this->reviewReason($a)));

        return ['rejected' => true];
    }

    /**
     * What undoing an accepted answer would do, with the token to undo it, and what it does in words. A later edit of
     * the setting is shown and blocks the undo.
     */
    public function undoPreview(array $a): array
    {
        $this->manage(false);
        $plan = $this->guard(fn (Questionnaires $q) => $q->undoPreview((int) ($a['answer'] ?? 0)));
        $notice = match (true) {
            $plan['blocked'] !== null => $this->t('questionnaire_undo_edited_later', $plan['blocked'], ['which' => $plan['later']['change'] === null ? 'outside aFina' : 'by change ' . $plan['later']['change']]),
            $plan['mode'] === Questionnaires::UNDO_CANCEL => $this->t('questionnaire_undo_cancel', self::UNDO_CANCEL),
            $plan['mode'] === Questionnaires::UNDO_RECORD => $this->t('questionnaire_undo_record', self::UNDO_RECORD),
            default => $this->t('questionnaire_undo_revert', self::UNDO_REVERT),
        };

        return ['mode' => $plan['mode'], 'change' => $plan['change'], 'status' => $plan['status'], 'token' => $plan['token'], 'preview' => $plan['preview']?->toArray(),
            'later' => $plan['later'], 'blocked' => $plan['blocked'] !== null, 'revert' => $plan['revert'], 'notice' => $notice];
    }

    /** @param array<string, mixed> $a answer, token (of undoPreview), reason */
    public function undo(array $a): array
    {
        $this->manage(true);

        return $this->guard(fn (Questionnaires $q) => $q->undo((int) ($a['answer'] ?? 0), self::text($a, 'token', 200), $this->access->actorId(), self::text($a, 'reason', 500)));
    }

    /** @param array<string, mixed> $a answer, reason. A flag that changes no setting and is no reversal; the notice says so. */
    public function disagree(array $a): array
    {
        $this->manage(true);

        return $this->guard(fn (Questionnaires $q) => $q->disagree((int) ($a['answer'] ?? 0), $this->access->actorId(), self::text($a, 'reason', 500)))
            + ['notice' => $this->t('questionnaire_disagree_not_reversal', self::NOT_REVERSAL)];
    }

    /**
     * Asking for an agent: drafts a request, shows it as the accountant will see it, and shares what was shown.
     *
     * @param array<string, mixed> $a action (subjects, draft, preview, share); subjects: connection (optional); to draft: as draft(); to share: request, hash, expires_on; reason, confirm
     */
    public function ask(array $a): array
    {
        $this->manage(false);
        $action = self::text($a, 'action', 16);

        if ($action === 'subjects') {
            return ['connections' => (new SetupAdmin($this->app, $this->access))->askable(self::text($a, 'connection', 36))];
        }

        if ($action === 'draft') {
            $this->confirmed($a, 'Tell the owner which questions go into the draft, for which connection and accountant, and call again with confirm=true only after they agreed.');
            $id = $this->draft(['recipient_user_id' => self::number($a, 'recipient_user_id')] + $a)['id'];

            return ['request' => $id, 'shared' => false, 'preview' => $this->askPreview($id)];
        }

        $id = self::text($a, 'request', 24);

        if ($action === 'preview') {
            return ['request' => $id, 'preview' => $this->askPreview($id)];
        }

        if ($action !== 'share') {
            throw AdminFailure::invalid('action', 'action is subjects, draft, preview or share.');
        }

        $this->confirmed($a, 'Show the owner the preview, the accountant and the last day, and call again with confirm=true only after they agreed.');
        $this->share(['id' => $id] + $a);

        return ['request' => $id, 'shared' => true, 'expires_at' => $this->guard(fn (Questionnaires $q) => $q->preview($id))['expires_at']];
    }

    /**
     * The requests with their answers for an agent, without anybody's name and without free text, which may hold one;
     * with `request` that one request with its questions, names and texts. Proposed values are masked. Writes nothing.
     *
     * @param array<string, mixed> $a request, or connection, environment, waiting, page, limit
     */
    public function answersForAgent(array $a): array
    {
        $this->manage(false);

        if (($id = self::text($a, 'request', 24)) !== '') {
            [$request, $answers] = $this->guard(static fn (Questionnaires $q) => [$q->preview($id), $q->answers($id)]);

            return ['request' => array_diff_key($request, ['hash' => 0]) + ['answers' => array_map(fn (array $answer) => $this->agentAnswer($answer, true), $answers)]];
        }

        $requests = $this->requests($a);

        if (self::flag($a, 'waiting')) {
            $requests = array_values(array_filter($requests, static fn (array $r) => $r['answers']['waiting'] > 0));
        }

        $page = max(1, self::number($a, 'page', 1));
        $limit = min(50, max(1, self::number($a, 'limit', 20)));
        $shown = array_slice($requests, min($page - 1, 1000) * $limit, $limit);

        return ['total' => count($requests), 'page' => $page, 'requests' => array_map(fn (array $r) => ['counts' => $r['answers'],
            'answers' => array_map(fn (array $answer) => $this->agentAnswer($answer, false), $this->guard(static fn (Questionnaires $q) => $q->answers($r['id'])))]
            + array_diff_key($r, ['recipient' => 0, 'recipient_user_id' => 0]), $shown)];
    }

    /**
     * Reviewing for an agent. Accepting an answer that proposes a setting value takes two calls: the first gives the
     * preview with its token and writes nothing, also with confirm=true; the second passes the token. Recording the
     * advice without the value has to be asked for with `advice_only`, so a forgotten token never does it.
     *
     * @param array<string, mixed> $a answer, decision (accept, reject), token, advice_only, reason, confirm
     */
    public function review(array $a): array
    {
        $this->manage(false);
        $id = self::number($a, 'answer');
        $decision = self::text($a, 'decision', 16);
        $token = self::text($a, 'token', 200);
        $adviceOnly = self::flag($a, 'advice_only');
        $call = ['answer' => $id] + $a;

        if (!in_array($decision, ['accept', 'reject'], true)) {
            throw AdminFailure::invalid('decision', 'decision is accept or reject.');
        }

        if ($token !== '' && ($adviceOnly || $decision === 'reject')) {
            throw AdminFailure::invalid('token', 'A token applies the proposed value: leave it out with advice_only or reject.');
        }

        if ($decision === 'accept' && $token === '' && !$adviceOnly) {
            $finishes = $this->guard(fn (Questionnaires $q) => $q->checkReview($id, $this->access->actorId()));
            $preview = $finishes ? null : $this->settingPreview($id);

            if ($preview !== null) {
                return ['answer' => $id, 'done' => false, 'preview' => $preview];
            }
        }

        $this->confirmed($a, 'Tell the owner which answer is accepted or turned down and what that does, and call again with confirm=true only after they agreed.');

        if ($decision === 'reject') {
            $this->reject($call);

            return ['answer' => $id, 'done' => true, 'status' => Questionnaires::REJECTED, 'change' => null];
        }

        return ['answer' => $id, 'done' => true] + $this->accept($call);
    }

    /** The request as its recipient reads it. */
    public function open(array $a): array
    {
        $this->answerer(false);

        return $this->guard(fn (Questionnaires $q) => $q->open(self::text($a, 'id', 24), $this->access->userId));
    }

    /** @param array<string, mixed> $a id, revision, subject, explanation, value (present when one is proposed) */
    public function answer(array $a): array
    {
        $this->answerer(true);

        return $this->guard(fn (Questionnaires $q) => $q->answer(self::text($a, 'id', 24), $this->access->userId, (int) ($a['revision'] ?? 0), self::text($a, 'subject', 320),
            self::text($a, 'explanation', 2000), array_key_exists('value', $a), $a['value'] ?? null));
    }

    /**
     * The requests of list(), with no permission check of its own: the caller has made it.
     *
     * @param array<string, mixed> $a connection, environment
     * @return list<array<string, mixed>>
     */
    private function requests(array $a): array
    {
        [$connection, $environment] = [self::text($a, 'connection', 800), self::text($a, 'environment', 800)];

        return array_values(array_filter($this->guard(fn (Questionnaires $q) => $q->list($connection ?: null)), static fn (array $r) => $environment === '' || $r['environment'] === $environment));
    }

    /** @return array{preview: ?array<string, mixed>, preview_error: ?string} what applying an answer would change, without the whole settings of the connection */
    private function shownPreview(int $answerId): array
    {
        try {
            return ['preview' => $this->settingPreview($answerId), 'preview_error' => null];
        } catch (AdminFailure $e) {
            return ['preview' => null, 'preview_error' => $e->getMessage()];
        }
    }

    /** @return ?array<string, mixed> the preview without the whole settings; null when the answer proposes no setting value */
    private function settingPreview(int $answerId): ?array
    {
        return self::shown($this->previewAnswer(['answer' => $answerId])['preview']);
    }

    /** @return array{undo: ?array<string, mixed>, undo_error: ?string} */
    private function shownUndo(int $answerId): array
    {
        try {
            $undo = $this->undoPreview(['answer' => $answerId]);
        } catch (AdminFailure $e) {
            return ['undo' => null, 'undo_error' => $e->getMessage()];
        }

        return ['undo' => ['preview' => self::shown($undo['preview'])] + $undo, 'undo_error' => null];
    }

    /**
     * @param ?array<string, mixed> $preview
     * @return ?array<string, mixed>
     */
    private static function shown(?array $preview): ?array
    {
        foreach ($preview['items'] ?? [] as $i => $item) {
            unset($preview['items'][$i]['current'], $preview['items'][$i]['proposed']);
            $preview['items'][$i]['hides_change'] = array_filter($item['diff'], static fn (array $place) => isset($place['hidden'])) !== [];
        }

        return $preview;
    }

    /** What the accountant will see, whom it is for, and the hash to share it. */
    private function askPreview(string $id): array
    {
        return $this->guard(fn (Questionnaires $q) => $q->preview($id));
    }

    /**
     * @param array<string, mixed> $answer of Questionnaires::answers()
     * @param bool $personal with names, accounts and free text
     */
    private function agentAnswer(array $answer, bool $personal): array
    {
        $own = $answer['respondent_user_id'] === $this->access->userId;
        $review = $answer['review'];
        $out = [
            'id' => $answer['id'],
            'subject' => $answer['subject'],
            'revision' => $answer['revision'],
            'source' => $answer['source'],
            'answered_on' => $answer['answered_on'],
            'status' => $answer['status'],
            'proposes' => $answer['proposes'],
            'proposed' => Questionnaires::masked($answer['subject'], $answer['proposed']),
            'own' => $own,
            'can_review' => $answer['status'] === Questionnaires::SUBMITTED && !$own && !($answer['hold']['active'] ?? false),
            'hold' => $answer['hold'],
            'review' => $review === null ? null : ['status' => $review['status'], 'change' => $review['change'], 'at' => $review['at']]
                + ($personal ? ['actor' => $review['actor'], 'reason' => $review['reason']] : []),
            'disagreed' => $answer['disagreed'],
            'late_change' => $answer['late_change'],
        ];

        return $personal ? $out + ['respondent' => $answer['respondent'], 'explanation' => $answer['explanation'], 'evidence' => $answer['evidence']] : $out;
    }

    /** Agents confirm every write explicitly, also when the owner told them to skip asking: they pass the flag themselves. */
    private function confirmed(array $a, string $what): void
    {
        if (!filter_var($a['confirm'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            throw AdminFailure::invalid('confirm', $what);
        }
    }

    /** The reason of a review: the owner may tell an agent to skip it (null, never a filler); the manager screen requires one. */
    private function reviewReason(array $a): ?string
    {
        $reason = self::text($a, 'reason', 500);

        return $reason === '' && $this->access->channel === Access::MCP ? null : $reason;
    }

    private function manage(bool $writes): void
    {
        if ($writes) {
            $this->gate?->check(false);
        }

        $this->access->require(Permissions::MANAGE);
    }

    private function answerer(bool $writes): void
    {
        if ($writes) {
            $this->gate?->check(false);
        }

        $this->access->require(Permissions::ADVICE_ANSWER);
    }

    private function guard(callable $call): mixed
    {
        try {
            return $call($this->app->bound(Questionnaires::class) ? $this->app->make(Questionnaires::class) : new Questionnaires($this->app));
        } catch (QuestionnaireException $e) {
            $message = $e->key === null ? $e->getMessage() : $this->t($e->key, $e->getMessage(), $e->params);
            // When accepting again is possible, for the screen to show in the manager's time zone.
            $retry = isset($e->params['until']) ? ['retry_at' => (string) $e->params['until']] : [];

            throw match ($e->reason) {
                QuestionnaireException::NOT_FOUND => AdminFailure::notFound($message),
                QuestionnaireException::CLOSED => AdminFailure::refused($message, 410),
                QuestionnaireException::OWN_ANSWER => new AdminFailure('refused', $message, 409, ['questionnaire_error' => $e->reason]),
                QuestionnaireException::STALE, QuestionnaireException::OUTDATED, QuestionnaireException::EDITED_LATER => AdminFailure::conflict($message, ['questionnaire_error' => $e->reason]),
                default => new AdminFailure('invalid', $message, 422, ['errors' => ['questionnaire' => [$message]]] + $retry),
            };
        } catch (SettingException $e) {
            $message = SecretMask::redact($e->getMessage(), 500);

            throw $e->reason === SettingException::STALE ? AdminFailure::conflict($message, ['setting_error' => $e->reason]) : new AdminFailure('refused', $message, 409, ['setting_error' => $e->reason]);
        } catch (CryptException) {
            throw AdminFailure::refused('No aFina secret is configured (AFINA_SECRET or core/custom/afina.secret), or it cannot read the stored credentials.');
        }
    }

    /**
     * A lang/en text of aFina, or the English given when none is loaded.
     *
     * @param array<string, scalar> $replace
     */
    private function t(string $key, string $english, array $replace = []): string
    {
        $translator = $this->app->bound('translator') ? $this->app->make('translator') : null;
        $full = 'aFina::global.' . $key;
        $found = $translator?->get($full, $replace);

        return is_string($found) && $found !== $full ? $found : $english;
    }

    /** @return list<string> */
    private static function subjects(array $a): array
    {
        $subjects = $a['subjects'] ?? [];
        $subjects = is_string($subjects) ? preg_split('/[\s,]+/', $subjects, -1, PREG_SPLIT_NO_EMPTY) : $subjects;

        if (!is_array($subjects) || count($subjects) > 50 || array_filter($subjects, static fn ($s) => !is_string($s) || strlen($s) > 320) !== []) {
            throw AdminFailure::invalid('subjects', 'subjects is a list of at most 50 setting ids.');
        }

        return array_values($subjects);
    }

    /** A whole number, never read out of other text. Without a default it is required. */
    private static function number(array $a, string $key, ?int $default = null): int
    {
        $value = $a[$key] ?? null;
        $number = $value === null || $value === '' ? $default : filter_var($value, FILTER_VALIDATE_INT, FILTER_NULL_ON_FAILURE);

        return $number ?? throw AdminFailure::invalid($key, "{$key} is a whole number.");
    }

    private static function flag(array $a, string $key): bool
    {
        return filter_var($a[$key] ?? false, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? throw AdminFailure::invalid($key, "{$key} is true or false.");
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
