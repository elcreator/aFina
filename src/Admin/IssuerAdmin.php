<?php

namespace Elcreator\aFina\Admin;

use Elcreator\aFina\Addresses\AddressRule;
use Elcreator\aFina\Commerce\NotFoundException;
use Elcreator\aFina\Commerce\OrderProviderInterface;
use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Documents\Issuers\DocumentIssuers;
use Elcreator\aFina\Documents\Issuers\IssuerAssignment;
use Elcreator\aFina\Documents\Issuers\IssuerDecision;
use Elcreator\aFina\Documents\Issuers\IssuerException;
use Elcreator\aFina\Documents\Issuers\IssuerRegistry;
use Elcreator\aFina\Documents\Issuers\IssuerRuleCheck;
use Elcreator\aFina\Documents\Issuers\IssuerRules;
use Elcreator\aFina\Documents\Issuers\IssuerRuleStore;
use Elcreator\aFina\Documents\Issuers\OrderIdentity;
use Elcreator\aFina\Events\Timestamp;
use Elcreator\aFina\Security\Permissions;
use Elcreator\aFina\Security\SecretMask;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\DB;

/**
 * Who issues the invoices of an order, for the manager module: the rules per environment, what one order gets, and
 * giving an order to another service. Same rules as {@see Operations}: the manager's own permission, the channel's
 * write gate, a reason and an actor on every change, and no customer data in the answers.
 */
final class IssuerAdmin
{
    /** Why new orders of an environment get no invoice unless a duty decides. */
    public const PROBLEM_UNSET = 'unset';
    public const PROBLEM_INVALID = 'invalid';

    /** The `error` of a change that is right but leaves something out; `issuer_warnings` in `extra` says what. */
    public const UNCONFIRMED = 'afina.issuer_warnings';

    private const ENVIRONMENTS = ['live', 'test'];

    public function __construct(private Container $app, private Access $access, private ?WriteGate $gate = null)
    {
    }

    /**
     * The rules of an environment with what is wrong or missing, and the services.
     *
     * @param array<string, mixed> $a environment (default live)
     */
    public function rules(array $a): array
    {
        $this->access->require(Permissions::VIEW);
        $environment = $this->environment($a);
        $store = $this->store();
        $state = $store->state($environment);
        $rules = $store->rules($environment);
        $services = $this->services($environment);
        $connected = array_column($services, 'connected', 'provider');
        $unreached = IssuerRuleCheck::unreached($rules->rules);
        $gaps = $rules->rules === [] ? [] : IssuerRuleCheck::gaps($rules->rules, false);
        $configured = $store->configured($environment);

        return [
            'environment' => $environment,
            'environments' => array_map(fn (string $e) => ['environment' => $e, 'rules' => count($store->rules($e)->entries), 'problem' => $this->problem($e)], self::ENVIRONMENTS),
            'installed' => $store->installed(),
            'services' => $services,
            'source' => $state['own'] ? 'database' : 'config',
            'revision' => $state['revision'],
            'updated_by' => $state['updated_by'],
            'updated_at' => self::time($state['updated_at']),
            'rules' => array_map(static fn (int $index, array $entry) => ['number' => $index + 1] + self::ruleView($entry) + [
                'connected' => $entry['valid'] ? $connected[$entry['rule']['provider']] ?? false : null,
                'unreached' => $unreached[$index] ?? null,
            ], array_keys($rules->entries), $rules->entries),
            // Of the whole setting; the mistake of a rule is in its row.
            'errors' => $rules->entries === [] ? $rules->errors : [],
            'valid' => $rules->errors === [],
            'problem' => $this->problem($environment),
            'gaps' => $gaps ?? [],
            'gaps_checked' => $gaps !== null,
            // The own list is started by copying, so the rules of the file are never left out without a word.
            'editable' => $state['own'] || ($configured->entries === [] && $configured->errors === []),
            'configured' => count($configured->entries),
            'configured_valid' => $configured->errors === [],
            'waiting' => $this->waiting($environment),
            'changes' => array_map(static fn (array $c) => ['before' => self::listView($c['before']), 'after' => self::listView($c['after']), 'at' => self::time($c['at'])] + $c, $store->changes($environment)),
            'can_check' => $this->app->bound(OrderProviderInterface::class),
        ];
    }

    /** @return array<string, string> a PROBLEM_* by environment, only for those with one */
    public function problems(): array
    {
        $this->access->require(Permissions::VIEW);

        return array_filter(array_combine(self::ENVIRONMENTS, array_map($this->problem(...), self::ENVIRONMENTS)));
    }

    /**
     * One change of the rules. A rule with a mistake is refused. A change after which some buyers match no rule any
     * more, or a rule is never reached, or that is too large to check for it, or that makes an address required
     * with every order, is refused once with UNCONFIRMED and saved with accept_warnings.
     *
     * @param array<string, mixed> $a environment, action (IssuerRuleStore::ACTIONS), expected_revision, reason,
     *        accept_warnings; rule (number, for change, move and delete), position (for add and move), provider and the
     *        IssuerRules::FIELDS as text (for add and change), confirm (for delete, copy and reset)
     */
    public function save(array $a): array
    {
        $this->gate?->check(false);
        $this->access->require(Permissions::MANAGE);
        $environment = $this->environment($a);
        $action = $this->text($a, 'action', 16);

        if (!in_array($action, IssuerRuleStore::ACTIONS, true)) {
            throw AdminFailure::invalid('action', 'action is one of ' . implode(', ', IssuerRuleStore::ACTIONS) . '.');
        }

        $store = $this->store();
        $state = $store->state($environment);
        $current = $store->rules($environment);
        $configured = $store->configured($environment);
        $expected = $this->text($a, 'expected_revision', 10);

        if (!ctype_digit($expected) || (int) $expected !== $state['revision']) {
            throw AdminFailure::conflict('Somebody changed the rules meanwhile. Look at the list below and try again.');
        }

        if (!$state['own'] && !in_array($action, ['copy', 'add'], true) || $action === 'add' && !$state['own'] && ($configured->entries !== [] || $configured->errors !== [])) {
            throw AdminFailure::refused('The rules of the config file are used. Copy them first, then change the copy here.');
        }

        if ($state['own'] && $action === 'copy') {
            throw AdminFailure::refused('This environment already has its own rules.');
        }

        $list = array_column($current->entries, 'rule');
        $index = in_array($action, ['change', 'move', 'delete'], true) ? $this->number($a, 'rule', count($list)) - 1 : null;
        $rule = null;

        if ($action === 'add' || $action === 'change') {
            $rule = $this->rule($a);
            $error = IssuerRules::fromConfig([$environment => [$rule]], $environment, array_keys($this->registry()->all()))->entries[0]['error'];

            if ($error !== null) {
                throw AdminFailure::invalid('rules', ucfirst($error) . '.');
            }
        }

        $new = match ($action) {
            'add' => self::inserted($list, $rule, $this->text($a, 'position', 4) === '' ? count($list) : $this->number($a, 'position', count($list) + 1) - 1),
            'change' => array_replace($list, [$index => $rule]),
            'move' => self::inserted(self::without($list, $index), $list[$index], $this->number($a, 'position', count($list)) - 1),
            'delete' => self::without($list, $index),
            'copy' => $list,
            'reset' => null,
        };
        $reason = $this->text($a, 'reason', 500);

        if ($reason === '') {
            throw AdminFailure::invalid('reason', 'A reason is required; it is kept in the audit trail.');
        }

        if (in_array($action, ['delete', 'copy', 'reset'], true) && !$this->flag($a, 'confirm')) {
            throw AdminFailure::invalid('rules', 'Tick the confirmation.');
        }

        if (!$this->flag($a, 'accept_warnings')) {
            $this->assertNoNewWarning($environment, $current, $new === null ? $configured : IssuerRules::fromConfig([$environment => $new], $environment, array_keys($this->registry()->all())));
        }

        try {
            $woken = $store->save($environment, $new, $state['revision'], $action, $this->access->actorId(), $reason);
        } catch (IssuerException $e) {
            throw AdminFailure::conflict($e->getMessage());
        } catch (\InvalidArgumentException $e) {
            throw AdminFailure::invalid('rules', $e->getMessage());
        }

        return ['environment' => $environment, 'action' => $action, 'revision' => $state['revision'] + 1, 'woken' => $woken];
    }

    /**
     * Who issues for one order, or would if it were asked now, and why. Writes nothing.
     *
     * @param array<string, mixed> $a order (the id in the shop)
     */
    public function check(array $a): array
    {
        $this->access->require(Permissions::VIEW);
        $order = $this->order($a);
        $identity = OrderIdentity::of($order);
        $issuers = $this->issuers();
        $stored = $issuers->assignment($identity);
        $assigned = $stored !== null && $stored->isAssigned();
        $asker = array_key_first($this->registry()->all());

        if (!$assigned && $asker === null) {
            throw AdminFailure::refused('No package that issues documents is installed.');
        }

        $decision = $assigned ? null : $issuers->preview($order, (string) $asker);
        $rule = $assigned ? $stored->rule : $decision->rule;
        $number = $decision !== null && str_starts_with($rule, 'rule:') ? (int) substr($rule, 5) : null;
        $entry = $number === null ? null : $this->store()->rules($identity->environment)->entries[$number - 1] ?? null;

        return [
            'order' => $identity->localId,
            'reference' => $order->reference,
            'source' => $identity->source,
            'environment' => $identity->environment,
            'state' => match (true) {
                $assigned => 'assigned',
                $stored?->state === IssuerAssignment::CONFLICT, $decision->code === IssuerDecision::CONFLICT => 'conflict',
                $decision->owner !== '' => 'expected',
                $decision->code === IssuerDecision::NONE => 'none',
                default => 'undecided',
            },
            // It is in the reviews only once a service asked for it.
            'in_review' => $stored !== null && !$assigned,
            'owner' => $assigned ? $stored->provider : $decision->owner,
            'rule' => $rule,
            'rule_view' => $entry === null ? null : self::ruleView($entry),
            'code' => $decision->code ?? '',
            'duty' => $assigned ? $stored->duty() : '',
            'message' => $decision === null || ($decision->owner !== '' && $rule !== IssuerDecision::REQUIRED) ? '' : $decision->message,
            'facts' => IssuerRules::facts($order),
            'assigned_by' => $assigned ? $stored->assignedBy : null,
            'assigned_at' => $assigned ? self::time($stored->assignedAt) : null,
            'decided_country' => $assigned ? $stored->country : null,
            'decisions' => $stored === null ? [] : array_map(static fn (array $d) => ['at' => self::time($d['at'])] + $d, $issuers->decisions($stored)),
            'services' => $this->services($identity->environment),
        ];
    }

    /**
     * Gives an order that has a service to another one, or to nobody. An order that waits is decided in the reviews.
     *
     * @param array<string, mixed> $a order, provider, reason, against_duty (when the present service has to issue by law)
     */
    public function assign(array $a): array
    {
        $this->gate?->check(true);
        $this->access->require(Permissions::MANAGE);
        $provider = $this->text($a, 'provider', 64);
        $reason = $this->text($a, 'reason', 500);

        if ($provider === '') {
            throw AdminFailure::invalid('provider', 'Choose the service.');
        }

        if ($reason === '') {
            throw AdminFailure::invalid('reason', 'A reason is required; it is kept in the audit trail.');
        }

        $identity = OrderIdentity::of($this->order($a));
        $stored = $this->issuers()->assignment($identity);

        if ($stored === null || !$stored->isAssigned()) {
            throw AdminFailure::refused('No service has this order yet. Once it waits for a decision, choose the service in Reviews.');
        }

        if ($stored->provider === $provider) {
            throw AdminFailure::refused("{$provider} already has this order.");
        }

        try {
            $assigned = $this->issuers()->assign($identity, $provider, $this->access->actorId(), $reason, againstDuty: $this->flag($a, 'against_duty'));
        } catch (IssuerException $e) {
            throw AdminFailure::refused(SecretMask::redact($e->getMessage(), 700));
        }

        return ['order' => $identity->localId, 'environment' => $identity->environment, 'owner' => $assigned->provider];
    }

    /** @throws AdminFailure UNCONFIRMED */
    private function assertNoNewWarning(string $environment, IssuerRules $before, IssuerRules $after): void
    {
        if ($after->errors !== []) {
            return; // decides nothing yet, and the store refuses a new mistake
        }

        if ($before->errors === [] && $after->rules === $before->rules) {
            return; // such as a copy of the config file
        }

        $connected = array_column($this->services($environment), 'connected');
        // A service that could not say may be a second one: without rules every order would wait.
        $single = count(array_filter($connected, static fn (?bool $c) => $c !== false)) <= 1;
        $wasSingle = count(array_filter($connected)) <= 1;
        $found = IssuerRuleCheck::unreached($after->rules);
        // A rule is as it was when it and the rules above it are.
        $unchecked = array_filter(array_keys($found, IssuerRuleCheck::UNCHECKED, true),
            static fn (int $i) => array_slice($after->rules, 0, $i + 1) !== array_slice($before->rules, 0, $i + 1));
        $raw = static fn (array $rules, array $found) => array_map('json_encode', array_intersect_key($rules, array_diff($found, [IssuerRuleCheck::UNCHECKED])));
        $unreached = array_diff($raw($after->rules, $found), $raw($before->rules, IssuerRuleCheck::unreached($before->rules)));
        // With wrong rules before, every order waited already.
        $was = ['rules' => $before->rules, 'single' => $wasSingle];
        $gaps = $before->errors !== [] ? [] : IssuerRuleCheck::gaps($after->rules, $single, $was);
        $waits = $before->errors !== [] || $gaps === null ? [] : IssuerRuleCheck::waits($after->rules, $was);

        // Cannot be undone, so it is said before and not only after.
        $address = $environment === 'live' && $after->rules !== [] && $this->app->make(AddressRule::class)->awaitsIssuerRules();

        if ($unreached === [] && $unchecked === [] && $gaps === [] && $waits === [] && !$address) {
            return;
        }

        throw new AdminFailure(self::UNCONFIRMED, 'Nothing is saved yet. Read the warnings at the form and confirm them.', 422, [
            'issuer_warnings' => [
                'gaps' => $gaps ?? [],
                'gaps_checked' => $gaps !== null,
                'waits' => $waits,
                'unreached' => array_map(static fn (int $i) => $i + 1, array_keys($unreached)),
                'unchecked' => array_map(static fn (int $i) => $i + 1, array_values($unchecked)),
                'empty' => $after->rules === [],
                'address' => $address,
            ],
        ]);
    }

    private function problem(string $environment): ?string
    {
        $rules = $this->store()->rules($environment);

        if ($rules->errors !== []) {
            // Without an issuing service nothing waits.
            return array_filter($this->services($environment), static fn (array $s) => $s['connected'] !== false) === [] ? null : self::PROBLEM_INVALID;
        }

        return $rules->rules === [] && count(array_filter($this->services($environment), static fn (array $s) => $s['connected'] === true)) > 1 ? self::PROBLEM_UNSET : null;
    }

    /** @return list<array{provider: string, label: string, connected: ?bool}> `connected` null: the package could not say */
    private function services(string $environment): array
    {
        $out = [];

        foreach ($this->registry()->all() as $provider => $issuer) {
            try {
                $connected = $issuer->issuesIn($environment);
            } catch (\Throwable) {
                $connected = null;
            }

            $out[] = ['provider' => $provider, 'label' => trim($issuer->label()) === '' ? $provider : trim($issuer->label()), 'connected' => $connected];
        }

        return $out;
    }

    private function waiting(string $environment): int
    {
        return $this->store()->installed()
            ? DB::table('afina_document_issuers')->where('environment', $environment)->where('state', '!=', IssuerAssignment::ASSIGNED)->count()
            : 0;
    }

    /** The order as the shop has it. */
    private function order(array $a): OrderSnapshot
    {
        $id = $this->text($a, 'order', 191);

        if ($id === '') {
            throw AdminFailure::invalid('order', 'Enter the order id.');
        }

        if (!$this->app->bound(OrderProviderInterface::class)) {
            throw AdminFailure::refused('No shop is connected to aFina on this site, so an order cannot be looked up.');
        }

        try {
            return $this->app->make(OrderProviderInterface::class)->get($id);
        } catch (NotFoundException) {
            throw AdminFailure::notFound('The shop has no order with the id ' . SecretMask::redact($id, 64) . '.');
        }
    }

    /**
     * A rule from the form: values separated by commas or spaces; an empty condition is left out.
     *
     * @return array{match: array<string, list<string>>, provider: string}
     */
    private function rule(array $a): array
    {
        $match = [];

        foreach (IssuerRules::FIELDS as $field) {
            $values = preg_split('/[\s,;]+/', $this->text($a, $field, 1000), -1, PREG_SPLIT_NO_EMPTY) ?: [];
            $values === [] || $match[$field] = $values;
        }

        return ['match' => $match, 'provider' => $this->text($a, 'provider', 64)];
    }

    /** @param array{rule: mixed, valid: bool, error?: ?string} $entry */
    private static function ruleView(array $entry): array
    {
        $rule = $entry['rule'];
        $match = $entry['valid'] ? $rule['match'] : [];

        return [
            'valid' => $entry['valid'],
            'match' => array_filter(array_combine(IssuerRules::FIELDS, array_map(static fn (string $f) => $match[$f] ?? null, IssuerRules::FIELDS))),
            'provider' => $entry['valid'] ? $rule['provider'] : null,
            'raw' => $entry['valid'] ? null : SecretMask::redact((string) json_encode($rule, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR), 500),
            'error' => $entry['error'] ?? null,
        ];
    }

    /** @return list<array<string, mixed>>|null a list of the audit; null where the config file was used */
    private static function listView(mixed $rules): ?array
    {
        return $rules === null ? null : array_map(static fn (mixed $rule) => self::ruleView([
            'rule' => $rule,
            'valid' => is_array($rule) && is_array($rule['match'] ?? null) && is_string($rule['provider'] ?? null) && array_filter($rule['match'], 'is_array') === $rule['match'],
        ]), is_array($rules) ? array_values($rules) : [$rules]);
    }

    /** @return list<mixed> */
    private static function inserted(array $list, mixed $rule, int $index): array
    {
        array_splice($list, $index, 0, [$rule]);

        return $list;
    }

    /** @return list<mixed> */
    private static function without(array $list, int $index): array
    {
        unset($list[$index]);

        return array_values($list);
    }

    private static function time(?\DateTimeInterface $at): ?string
    {
        return $at === null ? null : Timestamp::format($at);
    }

    private function environment(array $a): string
    {
        $environment = $this->text($a, 'environment', 8);

        return match (true) {
            $environment === '' => 'live',
            in_array($environment, self::ENVIRONMENTS, true) => $environment,
            default => throw AdminFailure::invalid('environment', 'The environment is live or test.'),
        };
    }

    private function number(array $a, string $key, int $max): int
    {
        $value = $this->text($a, $key, 4);

        return ctype_digit($value) && (int) $value >= 1 && (int) $value <= $max ? (int) $value : throw AdminFailure::invalid($key, "{$key} is a number from the list of rules.");
    }

    private function text(array $a, string $key, int $max): string
    {
        $value = is_scalar($a[$key] ?? null) ? trim((string) $a[$key]) : '';

        return strlen($value) <= $max ? $value : throw AdminFailure::invalid($key, "{$key} is at most {$max} bytes.");
    }

    private function flag(array $a, string $key): bool
    {
        return filter_var($a[$key] ?? false, FILTER_VALIDATE_BOOLEAN);
    }

    private function store(): IssuerRuleStore
    {
        return $this->app->make(IssuerRuleStore::class);
    }

    private function issuers(): DocumentIssuers
    {
        return $this->app->make(DocumentIssuers::class);
    }

    private function registry(): IssuerRegistry
    {
        return $this->app->make(IssuerRegistry::class);
    }
}
