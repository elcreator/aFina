<?php

namespace Elcreator\aFina\Admin;

use Elcreator\aFina\BuyerMail\BuyerMailSetting;
use Elcreator\aFina\BuyerMail\MailTemplateSetting;
use Elcreator\aFina\Commerce\OrderSources;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionException;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Periods\AgentNoticeSetting;
use Elcreator\aFina\Periods\BusinessZoneSetting;
use Elcreator\aFina\Security\CryptException;
use Elcreator\aFina\Security\Permissions;
use Elcreator\aFina\Security\SecretMask;
use Elcreator\aFina\Security\Actor;
use Elcreator\aFina\Settings\EffectiveDate;
use Elcreator\aFina\Settings\Kinds\ConnectionSettingKind;
use Elcreator\aFina\Settings\Kinds\MappingSettingKind;
use Elcreator\aFina\Settings\SettingChange;
use Elcreator\aFina\Settings\SettingChanges;
use Elcreator\aFina\Settings\SettingException;
use Elcreator\aFina\Settings\SettingHistory;
use Elcreator\aFina\Settings\SettingKey;
use Elcreator\aFina\Settings\SettingKinds;
use Elcreator\aFina\Settings\SettingPreview;
use Elcreator\aFina\Settings\SettingProposal;
use Elcreator\aFina\Settings\SettingRevision;
use Elcreator\aFina\Settings\SettingState;
use Elcreator\aFina\Support\BusinessZone;
use Illuminate\Container\Container;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Previewing, applying, planning, cancelling and taking back changes of settings, and reading their history, for the
 * manager module and the agent tools. Same rules as {@see Operations}: the manager's own permission (afina_manage for
 * all of it, the history included), the channel's write gate, an actor on every change, and answers made only of
 * {@see SettingPreview::toArray()}, {@see SettingChange::toArray()} and {@see SettingRevision::toArray()}: no hidden
 * value, and no credential, which is not a setting.
 *
 * The agent channel sends `confirm` and may leave the reason out (it is then empty, never a filler); the manager
 * channel always gives a reason.
 */
final class SettingAdmin
{
    public const MAX_SETTINGS = 20;

    /** What one value of a setting may weigh, as JSON. */
    private const MAX_VALUE_BYTES = 65536;

    private const PAGE = 25;

    public function __construct(private Container $app, private Access $access, private ?WriteGate $gate = null)
    {
    }

    /**
     * What a set of settings would change, or what taking back a change would do. Writes nothing.
     *
     * @param array<string, mixed> $a `settings` (see proposals()) or `revert` (a change id); `effective_on` and `time_zone`
     *        together for a later business date
     * @return array<string, mixed>
     */
    public function preview(array $a): array
    {
        $this->access->require(Permissions::MANAGE);
        $proposals = $this->wanted($a);
        $effective = $this->effective($a);

        return $this->shown($this->guard(fn (SettingChanges $c) => $c->preview($proposals, $effective)));
    }

    /**
     * Whether the preview behind a token still holds, for a change the caller saves its own way (a form that resumes
     * parked work); changes nothing.
     *
     * @param array<string, mixed> $a as preview(), and `token`
     * @return array<string, mixed> the fresh preview
     * @throws AdminFailure conflict when anything moved since
     */
    public function verify(array $a): array
    {
        $this->access->require(Permissions::MANAGE);
        $preview = $this->guard(fn (SettingChanges $c) => $c->preview($this->wanted($a), $this->effective($a)));

        if (!$this->sameBase($preview->token, $this->token($a))) {
            throw AdminFailure::conflict('The settings changed since the preview; nothing was stored. Look at a new preview.', ['setting_error' => SettingException::STALE]);
        }

        return $this->shown($preview);
    }

    /**
     * Stores a previewed change, at once or, with a date, for that business day. Wakes nothing and rewrites no
     * document: work that waits for a setting runs when it is next tried.
     *
     * @param array<string, mixed> $a as preview(), and `token`, `reason` and for agents `confirm`
     * @param ?bool $plan true: a date is required (plan); false: none is allowed (apply); null: either
     * @return array<string, mixed>
     */
    public function apply(array $a, ?bool $plan = null): array
    {
        $this->writeGate();
        $this->access->require(Permissions::MANAGE);
        $effective = $this->effective($a);

        if ($plan === true && $effective === null) {
            throw AdminFailure::invalid('effective_on', 'A plan needs the business date (effective_on) and the time zone of the business (time_zone).');
        }

        if ($plan === false && $effective !== null) {
            throw AdminFailure::invalid('effective_on', 'This changes the settings at once. To start on a date, plan the change.');
        }

        return $this->commit($a, $this->wanted($a), $effective, null);
    }

    /**
     * Gives the settings of a change the values they had before it, as a new version. Previewed with `revert` in
     * {@see preview()}; the earlier versions stay.
     *
     * @param array<string, mixed> $a `change`, `token`, optional date, `reason`, for agents `confirm`
     * @return array<string, mixed>
     */
    public function revert(array $a): array
    {
        $this->writeGate();
        $this->access->require(Permissions::MANAGE);
        $id = $this->changeId($a, 'change');

        return $this->commit($a, $this->wanted(['revert' => $id]), $this->effective($a), $id);
    }

    /**
     * Withdraws a change that waits for its date, or closes one that needs a person. Nothing is applied.
     *
     * @param array<string, mixed> $a `change`, `reason`, for agents `confirm`
     * @return array<string, mixed>
     */
    public function cancel(array $a): array
    {
        $this->writeGate();
        $this->access->require(Permissions::MANAGE);
        $id = $this->changeId($a, 'change');
        $reason = $this->reason($a);
        $change = $this->access->channel === Access::MCP && $this->historyStore()->installed() ? $this->historyStore()->change($id) : null;
        $this->peopleDecide(array_map(static fn (array $item) => SettingKey::fromArray($item['key']), $change->proposal ?? []));
        $this->confirmed($a, 'Tell the owner which change is withdrawn, and call again with confirm=true only after they agreed.');
        $outcome = 'refused';

        try {
            $change = $this->guard(fn (SettingChanges $c) => $c->cancel($id, $this->access->actorId(), $reason));
            $outcome = 'ok';

            return ['change' => $this->summary($change, true)];
        } finally {
            $this->log('cancel', $id, [], $reason, $outcome);
        }
    }

    /**
     * The changes, newest first; one change with the versions it made; or the versions of one setting.
     *
     * @param array<string, mixed> $a `change` for one change, or `connection` (with `domain` and `key` for a mapping,
     *        or with `kind` and `id` for another kind of the connection) for the versions of a setting; else `status`,
     *        `before` and `limit` of the list
     * @return array<string, mixed>
     */
    public function history(array $a): array
    {
        $this->access->require(Permissions::MANAGE);
        $history = $this->historyStore();

        if (!$history->installed()) {
            throw AdminFailure::refused('The settings history is not installed yet: run the aFina migrations.');
        }

        if (($a['change'] ?? '') !== '') {
            $id = $this->changeId($a, 'change');
            $change = $history->change($id) ?? throw AdminFailure::notFound("There is no change {$id}.");

            return ['change' => $this->summary($change, true) + ['revisions' => array_map($this->version(...), $history->revisionsOf($id))]];
        }

        if (($a['connection'] ?? '') !== '' || ($a['kind'] ?? '') !== '') {
            $key = $this->settingKey($a);
            $before = Input::revision($a, 'before_revision');

            return ['setting' => $key->toArray(), 'versions' => array_map($this->version(...), $history->revisions($key, $this->limit($a), $before))];
        }

        $status = $this->text($a, 'status', 16);

        if ($status !== '' && !in_array($status, [SettingChange::APPLIED, SettingChange::SCHEDULED, SettingChange::NEEDS_REVIEW, SettingChange::CANCELLED], true)) {
            throw AdminFailure::invalid('status', 'status is applied, scheduled, needs_review or cancelled.');
        }

        $before = Input::revision($a, 'before');
        $changes = $history->recent($status === '' ? null : $status, $this->limit($a), $before);

        return ['changes' => array_map(fn (SettingChange $c) => $this->summary($c, false), $changes),
            'next_before' => count($changes) === $this->limit($a) ? $changes[count($changes) - 1]->id : null];
    }

    /**
     * What the module's settings tab shows: the plans that wait, and the latest changes.
     *
     * @param array<string, mixed> $a `before` to page back
     * @return array<string, mixed>
     */
    public function overview(array $a): array
    {
        $this->access->require(Permissions::MANAGE);
        $history = $this->historyStore();

        if (!$history->installed()) {
            return ['installed' => false, 'planned' => [], 'changes' => [], 'next_before' => null];
        }

        $page = $this->history(['limit' => self::PAGE] + array_intersect_key($a, ['before' => true]));

        return ['installed' => true, 'planned' => array_map(fn (SettingChange $c) => $this->summary($c, false), $history->open()),
            'changes' => $page['changes'], 'next_before' => $page['next_before'], 'agent_notice' => $this->agentNotice(),
            'business_zone' => (array) BusinessZone::current()];
    }

    /** @return array{address: string, valid: bool, file: ?string} who is told about held adjustments of agents; file: the option that sets it */
    private function agentNotice(): array
    {
        $state = $this->app->make(AgentNoticeSetting::class)->read(AgentNoticeSetting::key());

        return ['address' => is_string($state->value) ? $state->value : '', 'valid' => $state->value === null || AgentNoticeSetting::valid($state->value),
            'file' => $state->managedBy === SettingState::FILE ? $state->where : null];
    }

    // ---------------------------------------------------------------- the change

    /**
     * @param array<string, mixed> $a
     * @param list<SettingProposal> $proposals
     * @return array<string, mixed>
     */
    private function commit(array $a, array $proposals, ?EffectiveDate $effective, ?int $reverts): array
    {
        $reason = $this->reason($a);
        $token = $this->token($a);
        $this->peopleDecide(array_map(static fn (SettingProposal $p) => $p->key, $proposals));
        $this->confirmed($a, 'Tell the owner exactly which settings change, and from when, and call again with confirm=true only after they agreed.');
        $this->destructive($proposals);

        $outcome = 'refused';
        $id = null;

        try {
            $change = $this->guard(fn (SettingChanges $c) => $c->apply($proposals, $token, $this->access->actorId(), $reason, $effective, $reverts));
            $id = $change->id;
            $outcome = $change->status;

            return ['change' => $this->summary($change, true)];
        } finally {
            $this->log($reverts !== null ? 'revert' : ($effective === null ? 'apply' : 'plan'), $id, $proposals, $reason, $outcome);
        }
    }

    /**
     * Refuses an agent a mapping that is an accounting decision, the e-mails to buyers and the time zone of the business: to change it, plan it, take it
     * back or withdraw its plan. A preview is how it proposes a value.
     *
     * @param list<SettingKey> $keys
     */
    private function peopleDecide(array $keys): void
    {
        $this->guard(function () use ($keys): void {
            $kinds = $this->app->make(SettingKinds::class);

            foreach ($keys as $key) {
                if (in_array($key->kind, [BuyerMailSetting::KIND, MailTemplateSetting::KIND], true) && Actor::isAgent($this->access->actorId())) {
                    throw new SettingException(SettingException::PEOPLE_ONLY, 'Only a person decides which e-mails buyers get and what they say. Tell the owner the value you propose; they save it in the E-mail tab of the manager.', $key);
                }

                if ($key->kind === BusinessZoneSetting::KIND && Actor::isAgent($this->access->actorId())) {
                    throw new SettingException(SettingException::PEOPLE_ONLY, BusinessZoneSetting::PEOPLE_ONLY, $key);
                }

                $kind = $key->kind === MappingSettingKind::KIND ? $kinds->get($key->kind) : null;
                $kind instanceof MappingSettingKind && $kind->assertMayDecide($key, $this->access->actorId());
            }
        });
    }

    /** @return array<string, mixed> */
    private function shown(SettingPreview $preview): array
    {
        $out = $preview->toArray();

        foreach ($preview->items as $i => $item) {
            // The difference says what changes; the whole of a connection's settings is not an agent's to read.
            unset($out['items'][$i]['current'], $out['items'][$i]['proposed']);
            // Where a value is hidden, not what it is: a form must not carry such a value from step to step.
            $out['items'][$i]['hidden'] = array_values(array_unique([...$item->shownCurrent->hidden, ...$item->shownValue->hidden]));
            $out['items'][$i]['hides_change'] = array_filter($item->diff, static fn (array $place) => isset($place['hidden'])) !== [];
        }

        return $out;
    }

    /** @param callable(SettingChanges): mixed $call */
    private function guard(callable $call): mixed
    {
        try {
            return $call($this->app->make(SettingChanges::class));
        } catch (SettingException $e) {
            $message = SecretMask::redact($e->getMessage(), 500);
            $extra = ['setting_error' => $e->reason] + ($e->key === null ? [] : ['setting' => $e->key->toArray()]);

            throw match ($e->reason) {
                SettingException::INVALID, SettingException::NOT_FUTURE => AdminFailure::invalid($e->reason === SettingException::NOT_FUTURE ? 'effective_on' : 'settings', $message),
                SettingException::NOT_FOUND => AdminFailure::notFound($message, $extra),
                SettingException::STALE, SettingException::SCHEDULED => AdminFailure::conflict($message, $extra),
                SettingException::PEOPLE_ONLY => new AdminFailure('refused', $message, 403, $extra),
                default => new AdminFailure('refused', $message, 409, $extra),
            };
        } catch (CryptException) {
            throw AdminFailure::refused('No aFina secret is configured (AFINA_SECRET or core/custom/afina.secret), or it cannot read the stored credentials.');
        }
    }

    // ---------------------------------------------------------------- what is asked for

    /**
     * The settings and values to preview or apply. One function for preview and apply: the token binds these values.
     *
     * `settings` is a list of at most 20 of:
     * - `{connection, config, replace?}`: the public settings of a connection. Without `replace` the config names only
     *   what changes (null removes a setting), as `afina.connection.save` does; with it the config is the whole.
     * - `{connection, domain, key, source?, value, json?}` or `{..., remove: true}`: one mapping.
     * - `{kind, id, environment?, connection_id?, value}` or `{..., remove: true}`: a setting of a package.
     *
     * @param array<string, mixed> $a
     * @return list<SettingProposal>
     */
    private function wanted(array $a): array
    {
        if (($a['revert'] ?? '') !== '') {
            return $this->guard(fn (SettingChanges $c) => $c->revert($this->changeId($a, 'revert')));
        }

        $items = $a['settings'] ?? null;

        if (is_string($items) && trim($items) !== '') {
            $items = json_decode($items, true, 64);
        }

        if (!is_array($items) || $items === [] || !array_is_list($items) || count($items) > self::MAX_SETTINGS) {
            throw AdminFailure::invalid('settings', 'settings is a list of 1 to ' . self::MAX_SETTINGS . ' settings to change.');
        }

        $out = [];

        foreach ($items as $item) {
            if (!is_array($item)) {
                throw AdminFailure::invalid('settings', 'Each setting is an object.');
            }

            $proposal = match (true) {
                isset($item['kind']) => $this->generic($item),
                isset($item['domain']) => $this->mapping($item),
                isset($item['config']) => $this->connectionConfig($item),
                default => throw AdminFailure::invalid('settings', 'A setting names a connection with its config, a mapping with domain and key, or a package\'s setting with kind and id.'),
            };

            // The text of an e-mail has a limit of its own, checked by its kind; JSON writes a byte as up to six.
            $max = $proposal->key->kind === MailTemplateSetting::KIND ? 6 * (MailTemplateSetting::MAX_BODY + 4096) : self::MAX_VALUE_BYTES;

            if (strlen((string) json_encode($proposal->value)) > $max) {
                throw AdminFailure::invalid('settings', 'A value is at most ' . intdiv($max, 1024) . ' KiB of JSON.');
            }

            $this->requireKnownSource($proposal);

            $out[] = $proposal;
        }

        return $out;
    }

    /** A mapping saved for a source no adapter reported is never applied; removing one stays possible. */
    private function requireKnownSource(SettingProposal $proposal): void
    {
        if ($proposal->value === null || $proposal->key->kind !== MappingSettingKind::KIND || !$this->app->bound(OrderSources::class)) {
            return;
        }

        $source = (string) MappingSettingKind::sourceOf($proposal->key);
        $sources = $this->app->make(OrderSources::class);

        if ($sources->isUnknown($source)) {
            throw AdminFailure::invalid('source', 'Unknown order source "' . $source . '"; known: ' . implode(', ', $sources->names()) . '.');
        }
    }

    /** @param array<string, mixed> $item */
    private function connectionConfig(array $item): SettingProposal
    {
        $connection = $this->connection($this->text($item, 'connection', 64));
        $config = $item['config'];

        if (is_string($config) && trim($config) !== '') {
            $config = json_decode($config, true, 32);
        }

        if (!is_array($config)) {
            throw AdminFailure::invalid('config', 'config is an object of field names and values.');
        }

        if (!filter_var($item['replace'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            $config = array_filter(array_replace($connection->config(), $config), static fn ($v) => $v !== null);
        }

        return new SettingProposal(ConnectionSettingKind::key($connection), $config);
    }

    /** @param array<string, mixed> $item */
    private function mapping(array $item): SettingProposal
    {
        $connection = $this->connection($this->text($item, 'connection', 64));
        $domain = $this->text($item, 'domain', 64);
        $key = $this->text($item, 'key', 191);

        if ($domain === '' || $key === '') {
            throw AdminFailure::invalid('settings', 'A mapping needs a domain and a key.');
        }

        $setting = MappingSettingKind::key($domain, $key, $connection->id(), $connection->environment(), $this->text($item, 'source', 64));

        if (filter_var($item['remove'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            return new SettingProposal($setting, null);
        }

        $value = $item['value'] ?? null;

        if ($value === null || $value === '' || $value === []) {
            throw AdminFailure::invalid('value', 'A mapping value is required; to remove the mapping, pass remove=true.');
        }

        if (filter_var($item['json'] ?? false, FILTER_VALIDATE_BOOLEAN) && is_string($value)) {
            $value = json_decode($value, true, 32);

            if ($value === null) {
                throw AdminFailure::invalid('value', 'With json=true the value is valid JSON text.');
            }
        }

        return new SettingProposal($setting, $value);
    }

    /** @param array<string, mixed> $item */
    private function generic(array $item): SettingProposal
    {
        $key = $this->settingKey($item);

        if (filter_var($item['remove'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            return new SettingProposal($key, null);
        }

        if (!array_key_exists('value', $item) || $item['value'] === null) {
            throw AdminFailure::invalid('value', 'A setting needs its whole new value; to remove it, pass remove=true.');
        }

        return new SettingProposal($key, $item['value']);
    }

    /** @param array<string, mixed> $a */
    private function settingKey(array $a): SettingKey
    {
        try {
            if (($a['kind'] ?? '') !== '' && ($a['kind'] !== ConnectionSettingKind::KIND || ($a['id'] ?? '') !== '')) {
                return new SettingKey($this->text($a, 'kind', 64), $this->text($a, 'id', 65535), $this->text($a, 'environment', 32), $this->text($a, 'connection_id', 36));
            }

            $connection = $this->connection($this->text($a, 'connection', 64));

            if (($a['domain'] ?? '') !== '') {
                return MappingSettingKind::key($this->text($a, 'domain', 64), $this->text($a, 'key', 191), $connection->id(), $connection->environment(), $this->text($a, 'source', 64));
            }

            return ConnectionSettingKind::key($connection);
        } catch (\InvalidArgumentException) {
            throw AdminFailure::invalid('settings', 'The setting is named by its kind and id, or by its connection (and domain and key for a mapping).');
        }
    }

    /** @param array<string, mixed> $a */
    private function effective(array $a): ?EffectiveDate
    {
        $date = $this->text($a, 'effective_on', 10);
        $zone = $this->text($a, 'time_zone', 64);

        if ($date === '' && $zone === '') {
            return null;
        }

        if ($date === '') {
            throw AdminFailure::invalid('effective_on', 'A time zone belongs to a date: give effective_on as well, or leave both out.');
        }

        try {
            return EffectiveDate::on($date, $zone);
        } catch (SettingException $e) {
            throw AdminFailure::invalid(str_contains($e->getMessage(), 'time zone') ? 'time_zone' : 'effective_on', $e->getMessage());
        }
    }

    private function connection(string $reference): Connection
    {
        $repository = $this->app->make(ConnectionRepository::class);

        try {
            return $repository->get($reference);
        } catch (ConnectionException) {
            try {
                return $repository->getByPublicId($reference);
            } catch (ConnectionException) {
                throw AdminFailure::notFound('No aFina connection has this id.');
            }
        }
    }

    // ---------------------------------------------------------------- answers

    /** @return array<string, mixed> */
    private function summary(SettingChange $change, bool $full): array
    {
        $out = $change->toArray();
        $labels = array_values(array_unique(array_column($change->proposal, 'label')));

        if ($labels === []) {
            $labels = array_values(array_unique(array_map(static fn (SettingRevision $r) => $r->label, $this->historyStore()->revisionsOf($change->id))));
        }

        $out['settings'] = $labels;

        if (!$full) {
            unset($out['impact'], $out['proposal']);
        }

        return $out;
    }

    /** @return array<string, mixed> a version without its value: the difference to the one before says what changed */
    private function version(SettingRevision $r): array
    {
        $out = $r->toArray();
        unset($out['value']);

        return $out;
    }

    // ---------------------------------------------------------------- arguments

    /** The token binds the preview; its first part says what the settings were and would become. */
    private function sameBase(string $fresh, string $given): bool
    {
        return $given !== '' && hash_equals(explode('-', $fresh, 2)[0], explode('-', $given, 2)[0]);
    }

    /** @param array<string, mixed> $a */
    private function token(array $a): string
    {
        $token = $this->text($a, 'token', 200);

        if ($token === '') {
            throw AdminFailure::invalid('token', 'token is required: the token of the preview of exactly this change.');
        }

        return $token;
    }

    /** @param array<string, mixed> $a */
    private function reason(array $a): string
    {
        $reason = $this->text($a, 'reason', 500);

        // Agents may leave it out when the owner says so; the manager screen always asks.
        if ($reason === '' && $this->access->channel !== Access::MCP) {
            throw AdminFailure::invalid('reason', 'A reason is required: say why, in the owner\'s words; it is kept in the history.');
        }

        return $reason;
    }

    /** Agents confirm every write explicitly, also when the owner told them to skip asking: they pass the flag themselves. */
    private function confirmed(array $a, string $what): void
    {
        if ($this->access->channel === Access::MCP && !filter_var($a['confirm'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            throw AdminFailure::invalid('confirm', $what);
        }
    }

    /** Removing a setting is as destructive as deleting a mapping: the agent channel needs the same permission. @param list<SettingProposal> $proposals */
    private function destructive(array $proposals): void
    {
        if (array_filter($proposals, static fn (SettingProposal $p) => $p->value === null) === []) {
            return;
        }

        if ($this->gate instanceof DestructiveCallGate) {
            $this->gate->checkDestructiveCall();
        } else {
            $this->gate?->check(true);
        }
    }

    /** @param array<string, mixed> $a */
    private function changeId(array $a, string $key): int
    {
        $value = $this->text($a, $key, 18);

        if (!ctype_digit($value) || (int) $value < 1) {
            throw AdminFailure::invalid($key, "{$key} is the number of a change from the history.");
        }

        return (int) $value;
    }

    /** @param array<string, mixed> $a */
    private function limit(array $a): int
    {
        $limit = $a['limit'] ?? self::PAGE;

        return is_numeric($limit) ? max(1, min(SettingHistory::MAX_PAGE, (int) $limit)) : self::PAGE;
    }

    /** @param array<string, mixed> $a */
    private function text(array $a, string $key, int $max): string
    {
        $value = $a[$key] ?? '';
        $value = is_scalar($value) ? trim((string) $value) : '';

        if (strlen($value) > $max) {
            throw AdminFailure::invalid($key, "{$key} is at most {$max} bytes.");
        }

        return $value;
    }

    private function writeGate(): void
    {
        $this->gate?->check(false);
    }

    private function historyStore(): SettingHistory
    {
        return $this->app->make(SettingHistory::class);
    }

    /**
     * Who, what kind of change and how it ended: never a value or a proposal.
     *
     * @param list<SettingProposal> $proposals
     */
    private function log(string $action, ?int $change, array $proposals, string $reason, string $outcome): void
    {
        $this->logger()->info('aFina settings change', [
            'actor_id' => $this->access->actorId(),
            'action' => $action,
            'change' => $change,
            'kinds' => array_values(array_unique(array_map(static fn (SettingProposal $p) => $p->key->kind, $proposals))),
            'reason' => $reason === '' ? null : SecretMask::redact($reason, 200),
            'outcome' => $outcome,
        ]);
    }

    private function logger(): LoggerInterface
    {
        try {
            $logger = $this->app->bound(LoggerInterface::class) ? $this->app->make(LoggerInterface::class) : null;
        } catch (\Throwable) {
            $logger = null;
        }

        return $logger instanceof LoggerInterface ? $logger : new NullLogger();
    }
}
