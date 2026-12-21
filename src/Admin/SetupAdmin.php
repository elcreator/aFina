<?php

namespace Elcreator\aFina\Admin;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Connections\ConnectionSources;
use Elcreator\aFina\Events\Timestamp;
use Elcreator\aFina\Guidance\SettingHelps;
use Elcreator\aFina\Guidance\SettingId;
use Elcreator\aFina\Security\Permissions;
use Elcreator\aFina\Setup\SetupChecks;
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
     * @param array<string, mixed> $a environment, connection, status; the counts are those before the status filter
     * @return array<string, mixed>
     */
    public function report(array $a): array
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
        ];
    }

    /**
     * The numbers alone. `applicable` leaves out what does not apply; what is unknown counts as not passed.
     *
     * @return array{installed: bool, ran_at: ?string, ran_by: ?string, stale: bool, counts: array<string, int>, applicable: int, passed: int}
     */
    public function summary(): array
    {
        $this->access->require(Permissions::VIEW);

        return $this->summed($this->rows());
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
            'scope' => $row->scope->toArray() + ['title' => $connection === null ? $row->scope->provider : $this->title($connection)],
            'note' => $row->result->note === '' ? '' : $this->text($row->result->note, '', $row->result->params),
            'evidence_at' => $row->result->evidenceAt === null ? null : Timestamp::format($row->result->evidenceAt),
            'ran_at' => Timestamp::format($row->ranAt),
            'since' => Timestamp::format($row->since),
            'findings' => array_map(fn (SetupFinding $f) => $this->finding($f), $row->result->findings),
        ];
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
