<?php

namespace Elcreator\aFina\Advice;

use Carbon\Carbon;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Events\Timestamp;
use Elcreator\aFina\Guidance\SettingId;
use Elcreator\aFina\Setup\SetupHealth;
use Elcreator\aFina\Setup\SetupRole;
use Elcreator\aFina\Setup\Checks\KernelCheck;
use Elcreator\aFina\Setup\SetupChecks;
use Elcreator\aFina\Setup\SetupStatus;
use Elcreator\aFina\Setup\SetupTarget;
use Illuminate\Contracts\Container\Container;

/**
 * Where professional review of each decision stands, apart from what the setup checks say. It reads the decisions the
 * last setup answers still list for an accountant or a tax adviser (a finding with a subject), and what the owner recorded; it runs no check and
 * writes nothing. Whether a check passed or a service is out of reach changes none of it, and none of it changes a check.
 */
final class AdviceBoard
{
    /** Kinds of adviser a setup finding can name for professional review. */
    private const ADVISERS = [SetupRole::ACCOUNTANT, SetupRole::TAX_ADVISER];

    public function __construct(private Container $app)
    {
    }

    /**
     * @return list<AdviceRow> the most pressing first: due, suggested, awaiting a response, owner-reported, confirmed
     */
    public function rows(?Carbon $now = null): array
    {
        $today = ($now ?? Carbon::now())->copy()->utc()->format('Y-m-d');
        $notes = $this->app->bound(AdviceNotes::class) ? $this->app->make(AdviceNotes::class) : new AdviceNotes();
        $standing = $notes->standing();
        $questions = $this->questions();
        $known = null;
        $rows = [];

        foreach ($questions as $key => $question) {
            if (!isset($standing[$key])) {
                $rows[$key] = new AdviceRow($question['subject'], $question['connection'], $question['topic'], $question['role'], AdviceState::SUGGESTED, true, topicParams: $question['params'], target: $question['target']);
            }
        }

        foreach ($standing as $key => $note) {
            $question = $questions[$key] ?? null;
            $state = AdviceState::from((string) $note->state);
            $due = $state === AdviceState::AWAITING_RESPONSE ? null : $this->due($note, $today);
            $rows[$key] = new AdviceRow(
                (string) $note->subject,
                (string) $note->connection_id,
                $question['topic'] ?? (string) $note->topic,
                $question['role'] ?? (SetupRole::tryFrom((string) $note->role) ?? SetupRole::ACCOUNTANT),
                $due === null ? $state : AdviceState::DUE,
                // A decision the checks do not list is closed only when the decisions checks are known.
                $question !== null ? true : (($known ??= $this->known()) ? false : null),
                $due === null ? null : $state,
                $due,
                $note->on_date === null ? null : (string) $note->on_date,
                $note->adviser === null ? null : (string) $note->adviser,
                $note->note === null ? null : (string) $note->note,
                $note->evidence === null ? null : (string) $note->evidence,
                $note->review_by === null ? null : (string) $note->review_by,
                (string) $note->actor,
                Timestamp::format(new \DateTimeImmutable((string) $note->created_at, new \DateTimeZone('UTC'))),
                $question['params'] ?? [],
                $question['target'] ?? null,
            );
        }

        $order = array_flip([AdviceState::DUE->value, AdviceState::SUGGESTED->value, AdviceState::AWAITING_RESPONSE->value, AdviceState::OWNER_REPORTED->value, AdviceState::CONFIRMED->value]);
        $rows = array_values($rows);
        usort($rows, static fn (AdviceRow $a, AdviceRow $b) => [$order[$a->state->value], $a->subject, $a->connectionId] <=> [$order[$b->state->value], $b->subject, $b->connectionId]);

        return $rows;
    }

    /**
     * How many decisions are in each state. Every state is listed, also with none.
     *
     * @param list<AdviceRow> $rows
     * @return array<string, int>
     */
    public static function counts(array $rows): array
    {
        $counts = array_fill_keys(array_column(AdviceState::cases(), 'value'), 0);

        foreach ($rows as $row) {
            $counts[$row->state->value]++;
        }

        return $counts;
    }

    /**
     * A fingerprint of the value of the setting, to tell later that it changed. It is not the value: the value stays
     * where it is. Null for anything but a field of an existing connection.
     */
    public function fingerprint(string $subject, string $connectionId): ?string
    {
        try {
            $id = SettingId::parse($subject);

            if ($id->kind !== SettingId::CONNECTION || $connectionId === '') {
                return null;
            }

            [$field, $inner] = array_pad(explode('.', $id->key, 2), 2, null);
            $value = $this->app->make(ConnectionRepository::class)->get($connectionId)->config()[$field] ?? null;
            $value = $inner === null ? $value : self::inner($value, explode('.', $inner));

            return hash('sha256', json_encode([$subject, $connectionId, $value], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
        } catch (\Throwable) {
            return null;
        }
    }

    /** The field inside a structured setting; inside a list, that field of every item. */
    private static function inner(mixed $value, array $path): mixed
    {
        if ($path === []) {
            return $value;
        }

        if (!is_array($value)) {
            return null;
        }

        if ($value !== [] && array_is_list($value)) {
            return array_map(static fn ($item) => self::inner($item, $path), $value);
        }

        return array_key_exists($path[0], $value) ? self::inner($value[$path[0]], array_slice($path, 1)) : null;
    }

    /**
     * Whether the decisions that wait for an adviser are known: the checks ran, and none of the checks that can list a
     * decision is unknown (aFina's decisions check, or a check of a package; a package that does not say, a check that
     * failed, an answer that is out of date). When not, the list is
     * what is recorded and what the answers still list, and may be missing decisions.
     */
    public function known(): bool
    {
        if (!$this->app->bound(SetupHealth::class) || !$this->app->make(SetupHealth::class)->installed()) {
            return false;
        }

        $rows = $this->app->make(SetupHealth::class)->rows();

        return $rows !== [] && array_filter($rows, fn ($row) => $this->lists($row->check) && ($row->status() === SetupStatus::UNKNOWN || self::beforeSubjects($row))) === [];
    }

    /** Whether a check can list a decision: aFina's own decisions check, and any check that is not one of aFina's technical ones. */
    private function lists(string $check): bool
    {
        return $check === 'decisions' || !($this->app->make(SetupChecks::class)->get($check) instanceof KernelCheck);
    }

    /** A decisions result stored before findings carried a subject lists decisions this board cannot read until the checks run again. */
    private static function beforeSubjects(object $row): bool
    {
        foreach ($row->result->findings as $finding) {
            if ($finding->subject === '' && in_array($finding->code, ['decision_open', 'setting_open'], true) && in_array($finding->who, self::ADVISERS, true)) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, array{subject: string, connection: string, topic: string, params: array<string, string>, role: SetupRole, target: ?SetupTarget}> by scope key */
    public function questions(): array
    {
        if (!$this->app->bound(SetupHealth::class)) {
            return [];
        }

        $health = $this->app->make(SetupHealth::class);
        $out = [];

        foreach ($health->installed() ? $health->rows() : [] as $row) {
            foreach ($row->result->findings as $finding) {
                // A check of any package lists a decision by giving its finding a subject and naming an adviser.
                if ($finding->subject === '' || !in_array($finding->who, self::ADVISERS, true)) {
                    continue;
                }

                $out[AdviceNotes::key($finding->subject, $row->scope->connectionId)] ??= ['subject' => $finding->subject, 'connection' => $row->scope->connectionId,
                    'topic' => $finding->message, 'params' => $finding->params, 'role' => $finding->who, 'target' => $finding->target];
            }
        }

        return $out;
    }

    /** Why a statement no longer holds: its day passed, or the setting has another value than when it was recorded. */
    private function due(object $note, string $today): ?string
    {
        if ($note->review_by !== null && $today > (string) $note->review_by) {
            return AdviceRow::DUE_DATE;
        }

        if ($note->fingerprint !== null) {
            $now = $this->fingerprint((string) $note->subject, (string) $note->connection_id);

            // A setting that cannot be read now, or whose connection is gone, has not been shown to be unchanged.
            return $now === null || !hash_equals((string) $note->fingerprint, $now) ? AdviceRow::DUE_CHANGED : null;
        }

        return null;
    }
}
