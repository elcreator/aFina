<?php

namespace Elcreator\aFina\Documents\Issuers;

use Carbon\Carbon;
use Elcreator\aFina\Delivery\Parking;
use Elcreator\aFina\Settings\SettingDecision;
use Elcreator\aFina\Settings\SettingRecorder;
use Elcreator\aFina\Settings\SettingState;
use Illuminate\Database\Connection as DbConnection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * The rules for who issues invoices, per environment. An environment uses its list from the database when it has one,
 * also an empty one, else the list of the config file (`document_issuers.rules`); the two are never mixed. save() is
 * with write() the only place that writes rules, and every write is recorded in the settings history (kind
 * `document_issuers`, {@see IssuerRuleSetting}). Nothing is cached: a long-running worker has to see a change.
 */
final class IssuerRuleStore
{
    public const ACTIONS = ['add', 'change', 'move', 'delete', 'copy', 'reset'];
    public const MAX_RULES = 200;

    private const TABLE = 'afina_document_issuer_rules';
    private const CHANGES = 'afina_document_issuer_rule_changes';
    /** Where the config file sets the rules. */
    public const CONFIG_KEY = 'cms.settings.aFina.document_issuers.rules';

    private bool $installed = false;
    private LoggerInterface $logger;

    /** @param \Closure(): mixed $config reads `document_issuers.rules` */
    /** @param ?SettingRecorder $recorder null: writes are not versioned (only tests leave it out) */
    public function __construct(private IssuerRegistry $registry, private \Closure $config, ?LoggerInterface $logger = null, private ?string $connection = null,
        private ?SettingRecorder $recorder = null)
    {
        $this->logger = $logger ?? new NullLogger();
    }

    /** The rules the environment uses now, by environment, for IssuerRules::fromConfig(). */
    public function setting(string $environment): mixed
    {
        $row = $this->row($environment);

        return $row === null || $row->rules === null ? ($this->config)() : [$environment => self::decoded($row->rules)];
    }

    /** The rules the environment uses now. */
    public function rules(string $environment): IssuerRules
    {
        return $this->read($this->setting($environment), $environment);
    }

    /** The rules of the config file, used or not. */
    public function configured(string $environment): IssuerRules
    {
        return $this->read(($this->config)(), $environment);
    }

    /**
     * The rules of the environment as a setting: its own list (MANAGER), else the config file when that has rules or a
     * mistake for it (FILE, its whole value: a mistake under another environment counts here too), else nothing.
     * The version is the row's revision. With $lock the caller is in a transaction and the row stays locked.
     */
    public function current(string $environment, bool $lock = false): SettingState
    {
        $locked = fn () => $this->db()->table(self::TABLE)->where('environment', $environment)->lockForUpdate()->first();
        $row = !$this->installed() ? null : ($lock ? $locked() : $this->row($environment));

        // Without a row nothing serialises the first observation of the config file's rules: two would both record it.
        if ($lock && $row === null && $this->installed()) {
            $this->placeholder($environment);
            $row = $locked();
        }

        $version = (int) ($row->revision ?? 0);
        $label = "Who issues invoices ({$environment})";

        if ($row !== null && $row->rules !== null) {
            return new SettingState(self::decoded($row->rules), $version, SettingState::MANAGER, $label);
        }

        $configured = $this->configured($environment);

        return $configured->entries !== [] || $configured->errors !== []
            ? new SettingState(($this->config)(), $version, SettingState::FILE, $label, self::CONFIG_KEY)
            : new SettingState(null, $version, SettingState::MANAGER, $label);
    }

    /** The value of current() or of a version of it, as IssuerRules::fromConfig() reads it. */
    public static function settingOf(mixed $value, string $managedBy, string $environment): mixed
    {
        return match (true) {
            $value === null => null,
            $managedBy === SettingState::FILE => $value,
            default => [$environment => $value],
        };
    }

    /** IssuerRules of a value of current() or of a version of it. */
    public function readValue(mixed $value, string $managedBy, string $environment): IssuerRules
    {
        return $this->read(self::settingOf($value, $managedBy, $environment), $environment);
    }

    /** @return array{own: bool, revision: int, updated_by: ?string, updated_at: ?Carbon} `own`: the environment does not use the config file */
    public function state(string $environment): array
    {
        $row = $this->row($environment);

        return [
            'own' => $row !== null && $row->rules !== null,
            'revision' => (int) ($row->revision ?? 0),
            'updated_by' => $row?->updated_by,
            // Revision 0: nobody changed the rules; the row may only be there to be locked.
            'updated_at' => $row?->updated_at === null || (int) $row->revision === 0 ? null : Carbon::parse((string) $row->updated_at),
        ];
    }

    /**
     * The last changes, the newest first; with $before only those made before then.
     *
     * @return list<array{revision: int, action: string, before: mixed, after: mixed, actor: string, reason: string, at: ?Carbon}> a list is
     *         null where the config file was used
     */
    public function changes(string $environment, int $limit = 10, ?\DateTimeInterface $before = null): array
    {
        if (!$this->installed()) {
            return [];
        }

        $list = static fn (?string $json) => $json === null ? null : self::decoded($json);

        return $this->db()->table(self::CHANGES)->where('environment', $environment)
            // As the rows were written: in the format of the connection.
            ->when($before !== null, static fn ($q) => $q->where('created_at', '<', Carbon::instance($before)))
            ->orderByDesc('revision')->limit($limit)->get()
            ->map(static fn (object $r) => ['revision' => (int) $r->revision, 'action' => (string) $r->action, 'before' => $list($r->rules_before),
                'after' => $list($r->rules_after), 'actor' => (string) $r->actor_id, 'reason' => (string) $r->reason,
                'at' => $r->created_at === null ? null : Carbon::parse((string) $r->created_at)])->values()->all();
    }

    /**
     * Replaces the list of an environment, records who, when, why and what it was, and has the waiting orders decided
     * again. A mistake that was not there before is refused; one that was may stay, so a list with two can be mended
     * one by one (until then it decides nothing, IssuerRules::$errors).
     *
     * @param list<mixed>|null $rules null: the environment uses the config file again
     * @param int $expectedRevision the revision the change was made from, 0 for the first one
     * @param string $action one of ACTIONS
     * @param string $actor `manager:5`, ...
     * @return int deliveries woken
     * @throws \InvalidArgumentException for a wrong rule
     * @throws IssuerException when somebody changed the rules meanwhile, or the migrations have not run
     */
    public function save(string $environment, ?array $rules, int $expectedRevision, string $action, string $actor, string $reason): int
    {
        $actor = trim($actor);

        if (!in_array($environment, ['live', 'test'], true) || !in_array($action, self::ACTIONS, true) || $actor === '' || strlen($actor) > 64) {
            throw new \InvalidArgumentException('A change of the rules needs live or test, an action and an operator id of 1 to 64 bytes.');
        }

        if ($rules !== null && (!array_is_list($rules) || count($rules) > self::MAX_RULES)) {
            throw new \InvalidArgumentException('The rules are a list of at most ' . self::MAX_RULES . '.');
        }

        if (!$this->installed()) {
            throw new IssuerException('Run the aFina migrations first.');
        }

        $this->db()->transaction(function () use ($environment, $rules, $expectedRevision, $action, $actor, $reason) {
            if (!$this->write($environment, $rules, $expectedRevision, $action, new SettingDecision($actor, $reason, SettingDecision::DIRECT))) {
                throw new IssuerException('Somebody changed the rules meanwhile. Nothing was saved.');
            }
        }, 3);

        return $this->wake($environment);
    }

    /**
     * Stores the list of an environment inside the caller's transaction, only over $expectedRevision, keeps the old
     * and new list in the change log and records the version with $decision. Wakes nothing.
     *
     * @param list<mixed>|null $rules null: the config file again
     * @return bool false when the revision moved; nothing is written then
     * @throws \InvalidArgumentException for a new mistake
     */
    public function write(string $environment, ?array $rules, int $expectedRevision, string $action, SettingDecision $decision): bool
    {
        $db = $this->db();
        $now = Carbon::now();
        // A row to lock for the first change; a refusal rolls it back with the caller's transaction.
        $this->placeholder($environment);
        $row = $db->table(self::TABLE)->where('environment', $environment)->lockForUpdate()->first();

        if ((int) $row->revision !== $expectedRevision) {
            return false;
        }

        $was = $this->current($environment);
        $before = $this->readValue($was->value, $was->managedBy, $environment);
        $after = $rules === null ? $this->configured($environment) : $this->read([$environment => $rules], $environment);
        self::assertNoNewMistake($before, $after);
        // As IssuerRules reads them, so the stored list has one spelling.
        $stored = $rules === null ? null : self::encoded(self::normalised($after));
        $db->table(self::TABLE)->where('environment', $environment)->update(['rules' => $stored, 'revision' => $expectedRevision + 1, 'updated_by' => $decision->actor, 'updated_at' => $now]);
        $db->table(self::CHANGES)->insert([
            'id' => (string) Str::uuid(),
            'environment' => $environment,
            'revision' => $expectedRevision + 1,
            'action' => $action,
            'rules_before' => $row->rules,
            'rules_after' => $stored,
            'actor_id' => (string) $decision->actor,
            'reason' => $decision->reason,
            'created_at' => $now,
        ]);
        // The history is on the default connection, the one the store has outside tests.
        $this->recorder?->record(IssuerRuleSetting::key($environment), $was, $this->current($environment), $decision);

        return true;
    }

    /**
     * Refuses a list with a mistake that was not there before.
     *
     * @return list<mixed>|null the list as it would be stored
     * @throws \InvalidArgumentException
     */
    public function check(string $environment, IssuerRules $before, ?array $rules): ?array
    {
        if ($rules !== null && (!array_is_list($rules) || count($rules) > self::MAX_RULES)) {
            throw new \InvalidArgumentException('The rules are a list of at most ' . self::MAX_RULES . '.');
        }

        $after = $rules === null ? $this->configured($environment) : $this->read([$environment => $rules], $environment);
        self::assertNoNewMistake($before, $after);

        return $rules === null ? null : self::normalised($after);
    }

    /** Has the waiting orders of the environment decided again. @return int deliveries woken */
    public function wake(string $environment): int
    {
        $db = $this->db();

        try {
            return Parking::wakeKey($db, DocumentIssuers::rulesSubject($environment)->key(), Carbon::now());
        } catch (\Throwable $e) {
            // The rules are stored; DocumentIssuers::refresh() sees the change within a minute.
            $this->logger->warning('aFina could not wake the deliveries that wait for a document issuer.', ['exception' => $e::class]);

            return 0;
        }
    }

    public function installed(): bool
    {
        return $this->installed = $this->installed || $this->db()->getSchemaBuilder()->hasTable(self::TABLE);
    }

    private static function assertNoNewMistake(IssuerRules $before, IssuerRules $after): void
    {
        if ($after->errors !== [] && $after->entries === []) {
            throw new \InvalidArgumentException(implode('; ', $after->errors));
        }

        $known = array_map(self::encoded(...), array_column(array_filter($before->entries, static fn (array $e) => $e['error'] !== null), 'rule'));

        foreach ($after->entries as $index => $entry) {
            if ($entry['error'] !== null && !in_array(self::encoded($entry['rule']), $known, true)) {
                throw new \InvalidArgumentException('Rule ' . ($index + 1) . ": {$entry['error']}.");
            }
        }
    }

    /** @return list<mixed> */
    private static function normalised(IssuerRules $rules): array
    {
        return array_column($rules->entries, 'rule');
    }

    private function read(mixed $setting, string $environment): IssuerRules
    {
        return IssuerRules::fromConfig($setting, $environment, array_keys($this->registry->all()));
    }

    /** What cannot be read is a mistake in the rules, never "no rules of its own". */
    private static function decoded(string $json): mixed
    {
        return json_decode($json, true) ?? 'unreadable';
    }

    private static function encoded(mixed $value): string
    {
        return (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);
    }

    /**
     * A row to lock for an environment without one: it reads as no row (no own list, revision 0). Before a transaction,
     * so concurrent first observations only wait for each other's row lock instead of racing to insert it.
     */
    public function ensureRow(string $environment): void
    {
        if ($this->installed() && $this->row($environment) === null) {
            $this->placeholder($environment);
        }
    }

    private function placeholder(string $environment): void
    {
        $now = Carbon::now();
        $this->db()->table(self::TABLE)->insertOrIgnore(['environment' => $environment, 'revision' => 0, 'created_at' => $now, 'updated_at' => $now]);
    }

    private function row(string $environment): ?object
    {
        return $this->installed() ? $this->db()->table(self::TABLE)->where('environment', $environment)->first() : null;
    }

    private function db(): DbConnection
    {
        return DB::connection($this->connection);
    }
}
