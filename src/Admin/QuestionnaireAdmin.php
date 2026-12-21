<?php

namespace Elcreator\aFina\Admin;

use Elcreator\aFina\Advice\QuestionnaireException;
use Elcreator\aFina\Advice\Questionnaires;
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
    public function __construct(private Container $app, private Access $access, private ?WriteGate $gate = null)
    {
    }

    /** @param array<string, mixed> $a connection, recipient_user_id, recipient, subjects, effective_on, time_zone */
    public function draft(array $a): array
    {
        $this->manage(true);

        // An answer of one's own would pass for an accountant's.
        if ((int) ($a['recipient_user_id'] ?? 0) === $this->access->userId) {
            throw AdminFailure::invalid('recipient_user_id', 'Ask the accountant through their own manager account, not yours.');
        }

        return ['id' => $this->guard(fn (Questionnaires $q) => $q->draft(self::text($a, 'connection', 36), (int) ($a['recipient_user_id'] ?? 0), self::text($a, 'recipient', 191),
            self::subjects($a), $this->access->actorId(), self::text($a, 'effective_on', 10) ?: null, self::text($a, 'time_zone', 64) ?: null))];
    }

    /** @param array<string, mixed> $a id, subjects, reason, effective_on, time_zone */
    public function edit(array $a): array
    {
        $this->manage(true);

        return ['revision' => $this->guard(fn (Questionnaires $q) => $q->edit(self::text($a, 'id', 24), self::subjects($a), $this->access->actorId(),
            self::text($a, 'reason', 500) ?: null, self::text($a, 'effective_on', 10) ?: null, self::text($a, 'time_zone', 64) ?: null))];
    }

    /** What the accountant will see, with the hash to share it. */
    public function preview(array $a): array
    {
        $this->manage(false);

        return $this->guard(fn (Questionnaires $q) => $q->preview(self::text($a, 'id', 24)) + ['answers' => $q->answers(self::text($a, 'id', 24)), 'events' => $q->events(self::text($a, 'id', 24))]);
    }

    /** @param array<string, mixed> $a id, hash, expires_on */
    public function share(array $a): array
    {
        $this->manage(true);
        $this->guard(fn (Questionnaires $q) => $q->share(self::text($a, 'id', 24), self::text($a, 'hash', 64), self::text($a, 'expires_on', 10), $this->access->actorId()));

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

    /** @param array<string, mixed> $a id, revision, subject, respondent, answered_on, explanation, value (present when one is proposed), evidence */
    public function recordOffline(array $a): array
    {
        $this->manage(true);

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

    /** @param array<string, mixed> $a answer, reason, token (to apply the previewed value; left out to accept the advice only) */
    public function accept(array $a): array
    {
        $this->manage(true);

        return $this->guard(fn (Questionnaires $q) => $q->accept((int) ($a['answer'] ?? 0), $this->access->actorId(), self::text($a, 'reason', 500),
            self::text($a, 'token', 200) ?: null));
    }

    /** @param array<string, mixed> $a answer, reason */
    public function reject(array $a): array
    {
        $this->manage(true);
        $this->guard(fn (Questionnaires $q) => $q->reject((int) ($a['answer'] ?? 0), $this->access->actorId(), self::text($a, 'reason', 500)));

        return ['rejected' => true];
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
            throw match ($e->reason) {
                QuestionnaireException::NOT_FOUND => AdminFailure::notFound($e->getMessage()),
                QuestionnaireException::CLOSED => AdminFailure::refused($e->getMessage(), 410),
                QuestionnaireException::STALE, QuestionnaireException::OUTDATED => AdminFailure::conflict($e->getMessage(), ['questionnaire_error' => $e->reason]),
                default => AdminFailure::invalid('questionnaire', $e->getMessage()),
            };
        } catch (SettingException $e) {
            $message = SecretMask::redact($e->getMessage(), 500);

            throw $e->reason === SettingException::STALE ? AdminFailure::conflict($message, ['setting_error' => $e->reason]) : new AdminFailure('refused', $message, 409, ['setting_error' => $e->reason]);
        }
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

    private static function text(array $a, string $key, int $max): string
    {
        $value = is_scalar($a[$key] ?? null) ? trim((string) $a[$key]) : '';

        if (strlen($value) > $max) {
            throw AdminFailure::invalid($key, "{$key} is at most {$max} bytes.");
        }

        return $value;
    }
}
