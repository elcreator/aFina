<?php

namespace Elcreator\aFina\Admin;

use Elcreator\aFina\Advice\AdviceBoard;
use Elcreator\aFina\Advice\AdviceNotes;
use Elcreator\aFina\Advice\AdviceRow;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionChecks;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Connections\ConnectionSources;
use Elcreator\aFina\Events\Timestamp;
use Elcreator\aFina\Guidance\SettingHelps;
use Elcreator\aFina\Guidance\SettingId;
use Elcreator\aFina\Security\Permissions;
use Elcreator\aFina\Setup\SetupChecks;
use Elcreator\aFina\Setup\SetupException;
use Elcreator\aFina\Setup\SetupFinding;
use Elcreator\aFina\Setup\SetupHealth;
use Elcreator\aFina\Setup\SetupRow;
use Elcreator\aFina\Setup\SetupStatus;
use Elcreator\aFina\Setup\SetupTarget;
use Elcreator\aFina\Support\Label;
use Illuminate\Container\Container;

/**
 * The answers of the setup checks for the manager module, in the reader's language. Same rules as {@see Operations}:
 * reading needs afina_view, running needs afina_manage. Reading runs no check, calls no service and writes nothing.
 */
final class SetupAdmin
{
    public function __construct(private Container $app, private Access $access, private ?WriteGate $gate = null)
    {
    }

    /**
     * Both dimensions side by side and never added up: `checks` are the technical answers, `advice` the state of
     * professional review of the decisions. An agent gets neither the adviser's name nor the owner's free text.
     *
     * @param array<string, mixed> $a environment, connection, status; the counts are those before the status filter
     * @return array<string, mixed>
     */
    public function report(array $a, bool $agent = false): array
    {
        $this->access->require(Permissions::VIEW);
        [$environment, $connection, $status] = array_map(static fn (string $key) => is_scalar($a[$key] ?? null) ? trim((string) $a[$key]) : '', ['environment', 'connection', 'status']);
        $wanted = SetupStatus::tryFrom($status);

        if ($status !== '' && $wanted === null) {
            throw AdminFailure::invalid('status', 'Unknown status; use ' . implode(', ', array_column(SetupStatus::cases(), 'value')) . '.');
        }

        $connections = [];

        foreach ($this->app->make(ConnectionRepository::class)->list() as $c) {
            $connections[$c->id()] = $c;
        }

        $all = $this->rows();
        $rows = array_values(array_filter($all, static fn (SetupRow $row) => ($environment === '' || in_array($row->scope->environment, ['', $environment], true))
            && ($connection === '' || $row->scope->connectionId === $connection)));
        $environments = array_values(array_unique(array_filter(array_map(static fn (SetupRow $row) => $row->scope->environment, $all))));
        sort($environments);

        // When the checks ran is told of all of them: a filter that matches none does not mean that none ran.
        return array_intersect_key($this->summed($all), ['ran_at' => 0, 'ran_by' => 0, 'stale' => 0]) + $this->summed($rows) + [
            'environments' => $environments,
            'connections' => array_map(fn (Connection $c) => ['id' => $c->id(), 'title' => $this->title($c)], array_values($connections)),
            'checks' => array_map(fn (SetupRow $row) => $this->view($row, $connections[$row->scope->connectionId] ?? null),
                $wanted === null ? $rows : array_values(array_filter($rows, static fn (SetupRow $row) => $row->status() === $wanted))),
            'advice' => $this->advice($environment, $connection, $connections, $agent),
        ];
    }

    /**
     * Records that advice was asked for, given or withdrawn, as the owner says it. The state follows from what is
     * given: a named adviser with a day and a reference is a confirmation, anything less an owner's report. It
     * changes no setting, no answer of a check and nothing sent to a service.
     *
     * @param array<string, mixed> $a subject, connection, answer, on, adviser, note, evidence, review_by, confirm
     * @return array<string, mixed>
     */
    public function record(array $a): array
    {
        $this->gate?->check(false);
        $this->access->require(Permissions::MANAGE);
        $text = static fn (string $key): string => is_scalar($a[$key] ?? null) ? trim((string) $a[$key]) : '';

        foreach (['subject' => 320, 'connection' => 36, 'answer' => 16, 'on' => 10, 'adviser' => 191, 'note' => 500, 'evidence' => 500, 'review_by' => 10] as $key => $max) {
            if (strlen($text($key)) > $max) {
                throw AdminFailure::invalid($key, "{$key} is at most {$max} bytes.");
            }
        }

        if (!filter_var($a['confirm'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            throw AdminFailure::invalid('confirm', 'Tell the owner exactly what is recorded, and call again with confirm=true only after they agreed.');
        }

        $subject = $text('subject');
        $connection = $text('connection');
        $notes = $this->app->bound(AdviceNotes::class) ? $this->app->make(AdviceNotes::class) : new AdviceNotes();

        if (!$notes->installed()) {
            throw AdminFailure::refused('Run the aFina migrations first.');
        }

        if ($subject === '') {
            throw AdminFailure::invalid('subject', 'subject is required: the setting id the question is about, as the setup list shows it.');
        }

        $history = $notes->history($subject, $connection);

        // A record outlives its connection: it can still be updated or withdrawn, a new one needs the connection.
        if ($connection !== '' && $history === []) {
            try {
                $this->app->make(ConnectionRepository::class)->get($connection);
            } catch (\Throwable) {
                throw AdminFailure::notFound('No connection with this id.');
            }
        }

        $board = new AdviceBoard($this->app);
        $scope = AdviceNotes::key($subject, $connection);
        $question = $board->questions()[$scope] ?? null;

        // Every decision belongs to a connection: a record for a scope nobody lists would never meet its question.
        if ($question === null && $history === []) {
            $listed = array_map(static fn (array $q) => $q['subject'] . ($q['connection'] === '' ? '' : ' (connection ' . $q['connection'] . ')'), array_slice(array_values($board->questions()), 0, 10));

            throw AdminFailure::invalid('subject', 'No decision with this subject and connection is listed or recorded. Use them exactly as afina.setup.list shows them'
                . ($listed === [] ? '; none is listed now.' : ': ' . implode(', ', $listed) . '.'));
        }

        try {
            $state = $notes->record($subject, $connection, $text('answer'), $this->access->actorId(), $text('on') ?: null, $text('adviser') ?: null, $text('note') ?: null,
                $text('evidence') ?: null, $text('review_by') ?: null, $question === null ? (string) ($history[0]->role ?? '') : $question['role']->value,
                $question === null ? ($history[0]->topic ?? null) : $this->text($question['topic'], '', $question['params']), $board->fingerprint($subject, $connection));
        } catch (SetupException $e) {
            throw AdminFailure::invalid('advice', $e->getMessage());
        }

        $row = array_values(array_filter($board->rows(), static fn (AdviceRow $r) => AdviceNotes::key($r->subject, $r->connectionId) === $scope))[0] ?? null;

        return ['subject' => $subject, 'connection' => $connection, 'recorded' => $state, 'advice' => $row === null ? null : $this->adviceRow($row, [], false)];
    }

    /**
     * The decisions of one connection that the checks list for an adviser now: those that can be put to an accountant.
     *
     * @return list<array<string, mixed>> as the rows of report()['advice'], without names and notes
     */
    public function openDecisions(string $connection): array
    {
        $this->access->require(Permissions::VIEW);

        return $connection === '' ? [] : array_values(array_filter($this->advice('', $connection, [], true)['rows'], static fn (array $row) => $row['open'] === true));
    }

    /**
     * What a question for an accountant may be about, for those who manage aFina without viewing it: ids and labels of
     * the open decisions by connection, and nothing else of the setup list.
     *
     * @return array{known: bool, connections: list<array{connection: string, title: string, subjects: list<array{subject: string, label: string}>}>} known
     *         false: the checks did not run, failed or are out of date, so decisions may be missing
     */
    public function askable(string $connection = ''): array
    {
        $this->access->require(Permissions::MANAGE);
        $connections = [];

        foreach ($this->app->make(ConnectionRepository::class)->list() as $c) {
            $connections[$c->id()] = $c;
        }

        $advice = $this->advice('', $connection, $connections, true);
        $out = [];

        foreach ($advice['rows'] as $row) {
            $id = $row['connection_id'];

            if ($row['open'] === true && isset($connections[$id])) {
                $out[$id] ??= ['connection' => $id, 'title' => $row['title'], 'subjects' => []];
                $out[$id]['subjects'][] = ['subject' => $row['subject'], 'label' => $row['topic']];
            }
        }

        return ['known' => $advice['known'], 'connections' => array_values($out)];
    }

    /**
     * The numbers alone. `applicable` leaves out what does not apply; what is unknown counts as not passed.
     *
     * @return array{installed: bool, ran_at: ?string, ran_by: ?string, stale: bool, counts: array<string, int>, applicable: int, passed: int}
     */
    public function summary(): array
    {
        $this->access->require(Permissions::VIEW);

        [$rows, $known] = $this->adviceState();

        return $this->summed($this->rows()) + ['advice' => AdviceBoard::counts($rows), 'advice_known' => $known];
    }

    /** Runs the checks on request. It asks no service: a connection is tested on its own page. */
    public function recheck(): array
    {
        $this->gate?->check(false);
        $this->access->require(Permissions::MANAGE);

        if (!$this->installed()) {
            throw AdminFailure::refused('Run the aFina migrations first.');
        }

        $this->health()->run($this->access->actorId());

        return $this->summary();
    }

    /** After a change of a setting. A failure is no failure of the change: the answers then show as out of date. */
    public function settingChanged(): void
    {
        try {
            $this->installed() && $this->health()->run($this->access->actorId());
        } catch (\Throwable) {
            // The scheduled run tries again.
        }
    }

    /** @param list<SetupRow> $rows */
    private function summed(array $rows): array
    {
        $counts = array_fill_keys(array_column(SetupStatus::cases(), 'value'), 0);
        $oldest = null;

        foreach ($rows as $row) {
            $counts[$row->status()->value]++;
            $oldest = $oldest === null || $row->ranAt < $oldest->ranAt ? $row : $oldest;
        }

        return [
            'installed' => $this->installed(),
            'ran_at' => $oldest === null ? null : Timestamp::format($oldest->ranAt),
            'ran_by' => $oldest?->by,
            'stale' => array_filter($rows, static fn (SetupRow $row) => $row->stale !== null) !== [],
            'counts' => $counts,
            'applicable' => count($rows) - $counts[SetupStatus::INAPPLICABLE->value],
            'passed' => $counts[SetupStatus::PASSED->value],
        ];
    }

    /** @return array<string, mixed> */
    private function view(SetupRow $row, ?Connection $connection): array
    {
        $check = $this->app->make(SetupChecks::class)->get($row->check);

        try {
            $label = $check === null ? $row->check : $this->text($check->label(), $row->check);
        } catch (\Throwable) {
            $label = $row->check;
        }

        return [
            'check' => $row->check,
            'label' => $label,
            'status' => $row->status()->value,
            'stale' => $row->stale,
            'basis' => $row->result->status === SetupStatus::INAPPLICABLE ? null : $row->result->basis?->value,
            'scope' => $row->scope->toArray() + ['title' => $connection === null ? $row->scope->provider : $this->title($connection)],
            'note' => $row->result->note === '' ? '' : $this->text($row->result->note, '', $row->result->params),
            'evidence_at' => $row->result->evidenceAt === null ? null : Timestamp::format($row->result->evidenceAt),
            'ran_at' => Timestamp::format($row->ranAt),
            'since' => Timestamp::format($row->since),
            'findings' => array_map(fn (SetupFinding $f) => $this->finding($f), $row->result->findings),
        ] + ($row->check === 'connection' && $connection !== null ? ['tests' => $this->app->make(ConnectionChecks::class)->view($connection)] : []);
    }

    /**
     * @return array{0: list<AdviceRow>, 1: bool} the rows, and whether the decisions that wait for an adviser are known;
     *         an error reads as not known, never as none
     */
    private function adviceState(): array
    {
        try {
            $board = new AdviceBoard($this->app);

            return $this->app->bound(SetupHealth::class) ? [$board->rows(), $board->known()] : [[], false];
        } catch (\Throwable) {
            return [[], false];
        }
    }

    /**
     * @param array<string, Connection> $connections
     * @return array{known: bool, counts: array<string, int>, rows: list<array<string, mixed>>, can_record: bool}
     */
    private function advice(string $environment, string $connection, array $connections, bool $agent): array
    {
        [$all, $known] = $this->adviceState();
        $rows = array_values(array_filter($all, static fn (AdviceRow $r) => ($connection === '' || $r->connectionId === $connection)
            && ($environment === '' || $r->connectionId === '' || ($connections[$r->connectionId] ?? null)?->environment() === $environment)));
        // Names and free text are personal data: for those who manage, on the manager pages.
        $private = !$agent && $this->access->can(Permissions::MANAGE);

        return [
            'known' => $known,
            'counts' => AdviceBoard::counts($rows),
            'rows' => array_map(fn (AdviceRow $r) => $this->adviceRow($r, $connections, $private), $rows),
            'can_record' => $private && (new AdviceNotes())->installed(),
        ];
    }

    /**
     * @param array<string, Connection> $connections
     * @return array<string, mixed>
     */
    private function adviceRow(AdviceRow $r, array $connections, bool $private): array
    {
        $connection = $connections[$r->connectionId] ?? null;
        $help = $this->app->bound(SettingHelps::class) ? $this->app->make(SettingHelps::class) : null;
        $target = $r->target ?? SetupTarget::setting($r->subject, $r->connectionId);

        return [
            'subject' => $r->subject,
            'connection_id' => $r->connectionId,
            'title' => $connection === null ? '' : $this->title($connection),
            'topic' => $this->text($r->topic, $r->subject, $r->topicParams),
            'who' => $r->role->value,
            'state' => $r->state->value,
            'recorded' => $r->recorded?->value,
            'due' => $r->due,
            'open' => $r->open,
            'on' => $r->on,
            'review_by' => $r->reviewBy,
            'recorded_at' => $r->recordedAt,
            'adviser_named' => $r->adviser !== null,
            'has_evidence' => $r->evidence !== null,
            'has_note' => $r->note !== null,
            'link' => $this->link($target),
            // The question to take to the adviser, where the setting has one.
            'guide' => $help !== null && str_starts_with($r->subject, SettingId::QUESTION . ':') ? $help->view($r->subject) : null,
        ] + ($private ? ['adviser' => $r->adviser, 'note' => $r->note, 'evidence' => $r->evidence, 'recorded_by' => $r->actor] : []);
    }

    /** @return array<string, mixed> */
    private function finding(SetupFinding $f): array
    {
        return [
            'status' => $f->status->value,
            'code' => $f->code,
            'message' => $this->text($f->message, $f->code, $f->params),
            'affects' => $this->text($f->affects, '', $f->params),
            'continues' => $f->continues,
            'who' => $f->who->value,
            'action' => $this->text($f->action, '', $f->params),
            'deadline' => $f->deadline?->format('Y-m-d'),
            'deadline_source' => $this->text($f->deadlineSource, ''),
            'link' => $f->target === null ? null : $this->link($f->target),
            // A question has no form of aFina's own: its help is shown here.
            'guide' => $f->target?->kind === SetupTarget::SETTING && str_starts_with($f->target->value, SettingId::QUESTION . ':')
                ? $this->app->make(SettingHelps::class)->view($f->target->value) : null,
        ];
    }

    /** @return array{tab: string, query: array<string, string>, fragment: string}|array{url: string}|null */
    private function link(SetupTarget $target): ?array
    {
        if ($target->kind === SetupTarget::URL) {
            return ['url' => $target->value];
        }

        // The edit form opens only for those who may save it.
        $manages = $this->access->can(Permissions::MANAGE);

        if ($target->kind === SetupTarget::TAB) {
            return ['tab' => $target->value, 'query' => $manages || $target->value !== 'connections' ? $target->query : array_diff_key($target->query, ['edit' => true]), 'fragment' => ''];
        }

        $id = SettingId::parse($target->value);

        return match ($id->kind) {
            SettingId::CONNECTION => ['tab' => 'connections', 'query' => $manages && $target->connectionId !== '' ? ['edit' => $target->connectionId] : [],
                'fragment' => $manages ? 'af-field-' . explode('.', $id->key)[0] : ''],
            SettingId::MAPPING => ['tab' => 'mappings', 'query' => $target->connectionId === '' ? [] : ['connection' => $target->connectionId],
                'fragment' => $this->app->make(SettingHelps::class)->find($id) === null ? '' : $id->anchor()],
            default => null,
        };
    }

    private function title(Connection $c): string
    {
        $schema = $this->app->bound(ConnectionSources::class) ? $this->app->make(ConnectionSources::class)->schema($c->provider()) : null;

        return $this->text($schema === null ? '' : $schema->name, $c->provider()) . ($c->accountKeyProvisional() ? '' : ' · ' . $c->accountKey());
    }

    /** @param array<string, string> $params */
    private function text(string $key, string $fallback, array $params = []): string
    {
        $text = Label::resolve($this->app, $key, $fallback, $params);

        return $text === $key && $params !== [] ? strtr($text, array_combine(array_map(static fn ($k) => ':' . $k, array_keys($params)), $params)) : $text;
    }

    /** False as well where the service provider did not run. */
    private function installed(): bool
    {
        return $this->app->bound(SetupHealth::class) && $this->health()->installed();
    }

    /** @return list<SetupRow> */
    private function rows(): array
    {
        return $this->installed() ? $this->health()->rows() : [];
    }

    private function health(): SetupHealth
    {
        return $this->app->make(SetupHealth::class);
    }
}
