<?php

namespace Elcreator\aFina\Documents\Issuers;

use Carbon\Carbon;
use Elcreator\aFina\Addresses\AddressCheck;
use Elcreator\aFina\Addresses\AddressRequests;
use Elcreator\aFina\Addresses\AddressRule;
use Elcreator\aFina\Checkpoints\CheckpointRepository;
use Elcreator\aFina\Checkpoints\CheckpointScope;
use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Delivery\CurrentDelivery;
use Elcreator\aFina\Delivery\DeliveryOperations;
use Elcreator\aFina\Delivery\DeliveryStatus;
use Elcreator\aFina\Delivery\Parking;
use Elcreator\aFina\Delivery\Subject;
use Elcreator\aFina\Documents\DocumentQueries;
use Elcreator\aFina\Security\SecretMask;
use Elcreator\aFina\Support\EventTime;
use Elcreator\aFina\Support\SiteDay;
use Illuminate\Database\Connection as DbConnection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Decides which one service issues the documents of an order, and keeps the decision. A package calls claim() when its
 * trigger has fired, before the first write to its service and before every later attempt to create a document.
 *
 * The first claim fixes the owner, whichever service asks: the service that already has a document of the order, else
 * the one that has to issue by law (IssuerAnswer::required()), else the first matching rule (IssuerRuleStore),
 * else the only service there is. The rules are those in force at the order's time, or the rules of now for an order
 * that waited for a decision (IssuerRuleSetting); the version is kept with the decision. From then on rules, addresses, disabled connections and time change nothing; only
 * assign() does, while no document exists. An order nobody can be chosen for stays unresolved, one item in the
 * reviews, and is decided again at every later claim.
 *
 * Before all that, also before a legal duty, an order without a country never gets its first document, and while every
 * order needs an address (AddressRule) none without the payer's complete one: it waits for a person
 * (AddressRequests), whoever issues.
 */
final class DocumentIssuers
{
    private const TABLE = 'afina_document_issuers';
    private const ACTIONS = 'afina_document_issuer_actions';
    private const SKIPS = 'afina_document_issuer_skips';

    /** A claim blocks a reassignment at least this long: the owner may be writing to its service right now. */
    public const MIN_CLAIM_SECONDS = 900;

    private int $claimSeconds;
    /** @var array<string, bool> whether the columns of the version of the rules exist, by name */
    private array $columns = [];
    private bool $claimable = false;
    private LoggerInterface $logger;

    /**
     * @param \Closure(string, ?\DateTimeInterface=, bool=): mixed $rules the rules of an environment at a time (null: now),
     *        recording (true) or only reading: an IssuerRuleVersion (IssuerRuleSetting::inForce()), or the rules by
     *        environment without a version
     * @param int $leaseSeconds the longer of the delivery and operation leases; a claim counts as running for twice as
     *                          long, at least MIN_CLAIM_SECONDS
     */
    public function __construct(
        private IssuerRegistry $registry,
        private \Closure $rules,
        private DocumentQueries $documents,
        private DeliveryOperations $deliveries,
        private CheckpointRepository $checkpoints,
        int $leaseSeconds = 300,
        ?LoggerInterface $logger = null,
        private ?string $connection = null,
        private ?AddressRule $addressRule = null,
        private ?AddressRequests $addressRequests = null,
    ) {
        $this->claimSeconds = max(self::MIN_CLAIM_SECONDS, 2 * $leaseSeconds);
        $this->logger = $logger ?? new NullLogger();
    }

    /**
     * Whether $provider issues the documents of the order. Fixes the owner when it can be decided, also when that is
     * another service, so a delivery that ends with "another service's order" never leaves the order without one.
     * For the owner it also marks that a write to its service may follow, which holds back assign() for a while:
     * call it right before every attempt, not once per order.
     *
     * Call it outside database transactions: the decision has to be committed before the remote call.
     *
     * @param string $connectionId the package's connection that will issue
     * @param string $actor who asked for it, such as `manager:5` for an issue by hand; empty: the package
     * @throws IssuerException inside a transaction, or for a provider that is not registered
     */
    public function claim(OrderSnapshot $order, string $provider, string $connectionId = '', string $actor = '', string $orderType = 'order'): IssuerDecision
    {
        $this->registered($provider);

        if (strlen($connectionId) > 36) {
            throw new \InvalidArgumentException('A connection id is at most 36 bytes.');
        }

        // A caller's rollback would erase the owner of a document that was already sent.
        if ($this->db()->transactionLevel() > 0) {
            throw new IssuerException('Claim an order outside database transactions, so the owner is committed before the remote call.');
        }

        $identity = OrderIdentity::of($order, $orderType);

        if (!$this->claimable()) {
            return $this->decision($identity, $provider, self::notReady());
        }

        $row = $this->row($identity);
        $held = $this->withoutAddress($order, $identity, $provider, $row);

        if ($held !== null) {
            $this->addressRequests?->ask($identity, $held['missing'], AddressRequests::DOCUMENT);

            return $this->decision($identity, $provider, $held);
        }

        if ($row === null || $row->state !== IssuerAssignment::ASSIGNED) {
            $actor = mb_strcut(trim($actor) === '' ? $provider : trim($actor), 0, 64);
            $row = $this->store($identity, $this->resolve($order, $identity, $row, true), $provider, $connectionId, $actor, $row === null);
        }

        if (is_object($row) && $row->state === IssuerAssignment::ASSIGNED) {
            $row = $this->answered($row, $provider, $connectionId);
        }

        return $this->decision($identity, $provider, (array) $row);
    }

    /**
     * What claim() would answer now, without fixing or recording anything: for a page that shows it. Never end a
     * delivery or issue on it; only claim() is safe against another worker and a change of rules.
     */
    public function preview(OrderSnapshot $order, string $provider, string $orderType = 'order'): IssuerDecision
    {
        $this->registered($provider);
        $identity = OrderIdentity::of($order, $orderType);

        if (!$this->installed()) {
            return $this->decision($identity, $provider, self::notReady());
        }

        $row = $this->row($identity);

        return $this->decision($identity, $provider, $this->withoutAddress($order, $identity, $provider, $row)
            ?? ($row !== null && $row->state === IssuerAssignment::ASSIGNED ? (array) $row : $this->resolve($order, $identity, $row, false)));
    }

    /** The stored decision; null when no service asked yet. */
    public function assignment(OrderIdentity $order): ?IssuerAssignment
    {
        $row = $this->installed() ? $this->row($order) : null;

        return $row === null ? null : IssuerAssignment::fromRow($row);
    }

    /**
     * Gives the order to a service by an operator's decision, or to nobody (IssuerDecision::NOBODY: no service issues
     * for it, such as an order invoiced by hand elsewhere). Deliveries that wait for the decision run again, and so do
     * those that ended because the order was another service's.
     *
     * Refused while a service other than the new owner has a document or an unfinished creation, or while the owner
     * may be writing to its service. For a conflict the new owner is one of the services that hold a document; the
     * others keep theirs and nothing is cancelled.
     *
     * @param string $actor `manager:5`, `console`, ...
     * @param string $reason kept in the audit; empty when the operator gave none
     * @param bool $openOnly only while the order is undecided (a review)
     * @param bool $againstDuty the operator read the duty (IssuerAssignment::duty()) and still takes the order from the
     *        service that has to issue by law; without it that is refused
     * @throws IssuerException
     * @throws \InvalidArgumentException for a bad operator id
     */
    public function assign(OrderIdentity $order, string $provider, string $actor, string $reason, bool $openOnly = false, bool $againstDuty = false): IssuerAssignment
    {
        $provider = trim($provider);
        $actor = trim($actor);
        $reason = trim($reason);

        $why = $reason === '' ? 'document issuer assigned' : $reason;

        if ($actor === '' || strlen($actor) > 64) {
            throw new \InvalidArgumentException('An operator id is 1 to 64 bytes.');
        }

        // The audit of a decision got its columns later than the tables.
        if (!$this->claimable() || !$this->db()->getSchemaBuilder()->hasColumn(self::ACTIONS, 'from_reason')) {
            throw new IssuerException('Run the aFina migrations first.');
        }

        $db = $this->db();
        $row = $db->transaction(function () use ($db, $order, $provider, $actor, $reason, $why, $openOnly, $againstDuty) {
            $now = Carbon::now();
            // A row to lock when no service asked yet; a refusal below rolls it back.
            $db->table(self::TABLE)->insertOrIgnore(self::values(self::unresolved(IssuerDecision::NOT_CHOSEN, '')) + $order->toArray()
                + ['id' => (string) Str::uuid(), 'created_at' => $now, 'updated_at' => $now]);
            $row = $this->row($order, true);
            $assigned = $row->state === IssuerAssignment::ASSIGNED;

            if ($openOnly && $assigned) {
                throw new IssuerException("The order is decided already: {$row->provider}.");
            }

            // Under the row lock: a claim waits for this transaction and then sees the new owner.
            $claimed = $assigned ? EventTime::read($row, 'claimed_at', EventTime::LATER) : null;
            $busyUntil = $claimed === null ? null : Carbon::instance($claimed)->addSeconds($this->claimSeconds)->setTimezone(SiteDay::zone());

            if ($busyUntil !== null && $busyUntil->greaterThan($now)) {
                throw new IssuerException("{$row->provider} may be issuing for this order right now; try again after {$busyUntil->toDateTimeString()}.");
            }

            $skipped = $db->table(self::SKIPS)->where('issuer_id', $row->id)->pluck('delivery_id')->map(static fn ($id) => (string) $id)->all();

            // It was told that the order is not its own and ends after this transaction looked for those that did.
            $running = $skipped === [] ? collect() : $db->table('afina_deliveries')->whereIn('id', $skipped)->where('status', DeliveryStatus::RUNNING)->get(['lease_until', 'lease_until_ts']);

            if ($running->contains(static fn (object $d) => EventTime::read($d, 'lease_until', EventTime::LATER) > $now)) {
                throw new IssuerException('A delivery of this order is running now; try again in a minute.');
            }

            $connectionId = $this->assertAssignable($order, $provider);
            $duty = IssuerAssignment::fromRow($row)->duty();

            if ($duty !== '' && $provider !== $row->provider && !$againstDuty) {
                throw new IssuerException("Giving the order away needs a confirmation of its own, because {$row->provider} has to issue for it by law: {$duty}");
            }

            // Choosing the same service again does not end its duty.
            $kept = $duty !== '' && $provider === $row->provider ? ['rule' => IssuerDecision::REQUIRED, 'reason' => $duty] : [];
            $db->table(self::TABLE)->where('id', $row->id)->update($this->stored($kept + [
                'rule' => 'operator', 'assigned_by' => $actor, 'assigned_at' => $now, 'updated_at' => $now,
            ] + EventTime::columns('claimed_at', null, EventTime::LATER) + self::assigned($provider, 'operator', $connectionId)));
            $db->table(self::ACTIONS)->insert($this->stored([
                'id' => (string) Str::uuid(),
                'issuer_id' => $row->id,
                'from_state' => $row->state,
                'from_provider' => (string) $row->provider,
                'from_rule' => $row->rule === '' ? null : $row->rule,
                'from_reason' => $row->reason, // the duty, or why it was undecided: the row forgets it
                'to_provider' => $provider,
                'actor_id' => $actor,
                'reason' => $reason === '' ? null : SecretMask::redact($reason, 500),
                'created_at' => $now,
                'from_rules_revision' => $row->rules_revision ?? null,
            ]));
            // In the transaction: an ended delivery has no recheck that would find the new owner later.
            $this->deliveries->requeueSkipped($skipped, $actor, $why);
            $db->table(self::SKIPS)->where('issuer_id', $row->id)->delete();

            return $this->row($order);
        }, 3);

        $this->decideAgain($order, $actor, $why);

        return IssuerAssignment::fromRow($row);
    }

    /** Has the deliveries that wait for this order ask again, after an operator changed something about it. */
    public function decideAgain(OrderIdentity $order, string $actor, string $why): void
    {
        $this->wake($order->issuerSubject());
        // Those that waited longer than `delivery.park.max_days`: dead, but still listed under what they waited for.
        try {
            $this->deliveries->retryCode('PARKED_EXPIRED', $actor, $why, null, $order->issuerSubject());
        } catch (\Throwable $e) {
            // What changed is stored; an operator can still retry the dead ones by that code.
            $this->logger->warning('aFina could not queue the expired deliveries of an order again.', ['exception' => $e::class]);
        }
    }

    /**
     * The operators' decisions about the order, the newest first.
     *
     * @return list<array{from: string, from_rule: string, from_reason: string, to: string, actor: string, reason: string, at: ?Carbon}>
     */
    public function decisions(IssuerAssignment $assignment, int $limit = 20): array
    {
        return $this->db()->table(self::ACTIONS)->where('issuer_id', $assignment->id)->orderByDesc('created_at')->orderByDesc('id')->limit($limit)->get()
            ->map(static fn (object $r) => ['from' => (string) $r->from_provider, 'from_rule' => (string) ($r->from_rule ?? ''), 'from_reason' => (string) ($r->from_reason ?? ''),
                'to' => (string) $r->to_provider, 'actor' => (string) $r->actor_id, 'reason' => (string) $r->reason,
                'at' => $r->created_at === null ? null : Carbon::parse((string) $r->created_at)])->values()->all();
    }

    /** @return list<string> what is wrong with the rules of the environment; empty when they can be used */
    public function ruleErrors(string $environment): array
    {
        return $this->rules($environment)->errors;
    }


    /**
     * The services that issue documents in the environment now.
     *
     * @return array<string, DocumentIssuer> by provider id
     */
    public function issuing(string $environment): array
    {
        return array_filter($this->registry->all(), static fn (DocumentIssuer $issuer) => $issuer->issuesIn($environment));
    }

    /**
     * Wakes the undecided orders of an environment when its rules or issuing services changed since the last call, for
     * `afina:documents:issuers` every minute. A package whose accepts() changed calls rulesChanged() itself.
     *
     * @return bool whether anything changed
     */
    public function refresh(string $environment): bool
    {
        $rules = $this->rulesAt($environment, null, false);
        // The review too: orders held by a plan that was not applied are decided again once it is closed.
        $state = hash('sha256', json_encode([$rules->setting, $rules->review, array_keys($this->issuing($environment)), array_keys($this->registry->all())],
            JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR) ?: '');
        $scope = new CheckpointScope('afina.document_issuers', 'rules', environment: $environment);

        if (($this->checkpoints->get($scope)?->cursor['state'] ?? null) === $state) {
            return false;
        }

        // Woken before it is remembered: a crash in between wakes once more instead of never.
        $this->rulesChanged($environment);
        $this->checkpoints->locked($scope, static fn () => ['state' => $state]);

        return true;
    }

    /** Has the undecided orders of an environment decided again. @return int deliveries woken */
    public function rulesChanged(string $environment): int
    {
        return $this->wake(self::rulesSubject($environment));
    }

    /** The subject undecided orders wait on for a change of rules or services. */
    public static function rulesSubject(string $environment): Subject
    {
        return Subject::of(['source' => 'afina', 'entity_type' => 'document_issuer_rules', 'entity_id' => $environment]);
    }

    /**
     * Why the order gets no first document yet: its address. Null when nothing is missing, when it has a document
     * already, and when the asking service will not issue for it anyway.
     *
     * @return array<string, mixed>|null an unresolved decision with the `missing` fields
     */
    private function withoutAddress(OrderSnapshot $order, OrderIdentity $identity, string $provider, ?object $row): ?array
    {
        $country = IssuerRules::facts($order)['country'];
        $missing = $this->addressRule?->enforced() === true ? AddressCheck::missing($order->billingAddress) : ($country === null ? [AddressCheck::COUNTRY] : []);

        if ($missing === [] || ($row !== null && $row->state === IssuerAssignment::ASSIGNED && $row->provider !== $provider)) {
            return null;
        }

        try {
            if ($this->holders($identity) !== [] || !$this->ask($provider, fn () => $this->registry->get($provider)->issuesIn($identity->environment))) {
                return null;
            }
        } catch (IssuerException $e) {
            return ['missing' => [], 'country' => $country] + self::unresolved(IssuerDecision::CHECK_FAILED, $e->getMessage());
        }

        return ['missing' => $missing, 'country' => $country] + (in_array(AddressCheck::COUNTRY, $missing, true)
            ? self::unresolved(IssuerDecision::NO_COUNTRY, 'The order does not say the country of the buyer.')
            : self::unresolved(IssuerDecision::NO_ADDRESS, 'The address of the buyer is not complete; it lacks: ' . implode(', ', $missing) . '.'));
    }

    /**
     * Decides from local data, without writing.
     *
     * @return array<string, mixed> column values of the decision; state '' when no service issues in the environment
     */
    private function resolve(OrderSnapshot $order, OrderIdentity $identity, ?object $row, bool $record): array
    {
        // Asked before and undecided: it waits for a person, and a change of the rules is one of the answers.
        $at = $row !== null && $row->state !== IssuerAssignment::ASSIGNED ? null : self::orderTime($order);
        $facts = IssuerRules::facts($order);
        $country = ['country' => $facts['country']];

        try {
            $holders = $this->holders($identity);

            if (count($holders) > 1) {
                $names = array_keys($holders);

                return ['state' => IssuerAssignment::CONFLICT, 'providers' => $names] + $country + self::unresolved(IssuerDecision::CONFLICT,
                    'Several services have documents of this order (' . implode(', ', $names) . '); none of them issues a new one.');
            }

            if ($holders !== []) {
                return $country + self::assigned((string) array_key_first($holders), 'document', (string) current($holders));
            }

            $issuing = [];

            foreach ($this->registry->all() as $provider => $issuer) {
                $issuing[$provider] = $this->ask($provider, static fn () => $issuer->issuesIn($identity->environment));
            }

            return $country + $this->choose($order, $identity->environment, $facts, $issuing, $at, $record);
        } catch (IssuerException $e) {
            return $country + self::unresolved(IssuerDecision::CHECK_FAILED, $e->getMessage());
        }
    }

    /**
     * The owner of an order without any document.
     *
     * @param array<string, string|null> $facts
     * @param array<string, bool> $issuing by registered provider
     * @return array<string, mixed>
     */
    private function choose(OrderSnapshot $order, string $environment, array $facts, array $issuing, ?\DateTimeInterface $at, bool $record): array
    {
        $active = array_keys(array_filter($issuing));

        if ($active === []) {
            return ['state' => ''] + self::unresolved(IssuerDecision::NONE, "No service of the {$environment} environment issues documents.");
        }

        $answers = [];

        foreach ($active as $provider) {
            $answers[$provider] = $this->ask($provider, fn () => $this->registry->get($provider)->accepts($order));
        }

        // Before the rules, also missing or wrong ones: they are the shop's preference.
        if (($duty = self::duty($answers)) !== null) {
            return $duty;
        }

        $version = $this->rulesAt($environment, $at, $record);

        if ($version->review !== null) {
            return self::unresolved($version->review, $version->review === IssuerDecision::RULES_PLAN_OPEN
                ? 'A planned change of the rules for who issues invoices was due by the time of this order and is not applied; it waits in Reviews.'
                : 'The version of the rules for who issues invoices that counts for this order cannot be read back.');
        }

        return ['rules_revision' => $version->revision]
            + $this->byRules(IssuerRules::fromConfig($version->setting, $environment, array_keys($this->registry->all())), $environment, $facts, $issuing, $active, $answers);
    }

    /**
     * The owner by the rules, after no duty decided.
     *
     * @param array<string, string|null> $facts
     * @param array<string, bool> $issuing
     * @param list<string> $active
     * @param array<string, IssuerAnswer> $answers
     * @return array<string, mixed>
     */
    private function byRules(IssuerRules $rules, string $environment, array $facts, array $issuing, array $active, array $answers): array
    {
        if ($rules->errors !== []) {
            return self::unresolved(IssuerDecision::RULES_INVALID, 'The rules for who issues invoices have a mistake: ' . implode('; ', $rules->errors) . '.');
        }

        if ($rules->rules === []) {
            return count($active) === 1 ? self::assigned($active[0], 'only') : self::unresolved(IssuerDecision::NOT_CHOSEN,
                "Several services issue documents in the {$environment} environment (" . implode(', ', $active) . ') and no rule chooses between them.');
        }

        // Also for rules that do not look at it: the owner is fixed for good, and which service may issue is a matter of the country.
        if ($facts['country'] === null) {
            return self::unresolved(IssuerDecision::NO_COUNTRY, 'The order does not say the country of the buyer as a two-letter code.');
        }

        $refused = [];

        foreach ($rules->rules as $index => $rule) {
            $number = $index + 1;
            $provider = $rule['provider'];
            $match = IssuerRules::matches($rule['match'], $facts);

            if ($match === false) {
                continue;
            }

            if ($match !== true) {
                // Going on to the next rule would guess that this one does not apply.
                return self::unresolved(str_ends_with($match, 'country') ? IssuerDecision::NO_COUNTRY : IssuerDecision::FACT_MISSING,
                    "Rule {$number} depends on {$match}, which the order does not say" . (str_ends_with($match, 'country') ? ' as a two-letter code.' : '.'));
            }

            if (!$issuing[$provider]) {
                return self::unresolved(IssuerDecision::NOT_CONNECTED, "Rule {$number} picks {$provider}, which has no connection that issues documents in the {$environment} environment.");
            }

            $answer = $answers[$provider];

            if ($answer->answer === IssuerAnswer::YES) {
                return self::assigned($provider, 'rule:' . $number);
            }

            if ($answer->answer === IssuerAnswer::UNCLEAR) {
                return self::unresolved(IssuerDecision::UNCLEAR, "Rule {$number} picks {$provider}, which cannot tell whether it takes the order: {$answer->reason}");
            }

            $refused[] = "{$provider} (rule {$number}) does not take it: {$answer->reason}";
        }

        return self::unresolved(IssuerDecision::NO_RULE, 'No rule gives the order to a service' . ($refused === [] ? '.' : '; ' . implode('; ', $refused)));
    }

    /**
     * The decision a legal duty makes; null when no service names one.
     *
     * @param array<string, IssuerAnswer> $answers by provider
     * @return array<string, mixed>|null
     */
    private static function duty(array $answers): ?array
    {
        $reasons = static fn (string $kind) => array_map(static fn (IssuerAnswer $a) => $a->reason,
            array_filter($answers, static fn (IssuerAnswer $a) => $a->answer === $kind));
        $list = static fn (array $of) => implode('; ', array_map(static fn (string $p, string $reason) => "{$p}: {$reason}", array_keys($of), $of));
        $required = $reasons(IssuerAnswer::REQUIRED);
        $open = $reasons(IssuerAnswer::MAY_BE_REQUIRED);

        // Also beside a certain duty of another service: there may be two.
        if ($open !== []) {
            return self::unresolved(IssuerDecision::MAY_BE_REQUIRED, implode(', ', array_keys($open)) . ' may have to issue for this order by law, but cannot tell'
                . ($required === [] ? '' : '; ' . implode(', ', array_keys($required)) . ' has to') . '. ' . $list($open + $required));
        }

        if (count($required) > 1) {
            return self::unresolved(IssuerDecision::SEVERAL_REQUIRED,
                'Several services have to issue for this order by law (' . implode(', ', array_keys($required)) . '). ' . $list($required));
        }

        return $required === [] ? null
            : ['reason' => SecretMask::redact((string) current($required), 500)] + self::assigned((string) array_key_first($required), IssuerDecision::REQUIRED);
    }

    /**
     * Who has a document or an unfinished creation of the order, with its connection.
     *
     * @return array<string, string> connection id by provider
     * @throws IssuerException when a service cannot say
     */
    private function holders(OrderIdentity $order): array
    {
        $holders = $this->documents->issuersOf($order);

        foreach ($this->registry->all() as $provider => $issuer) {
            $holding = $this->ask($provider, static fn () => $issuer->holds($order));

            if ($holding !== null) {
                $holders[$provider] = $holding->connectionId !== '' ? $holding->connectionId : ($holders[$provider] ?? '');
            }
        }

        ksort($holders);

        return $holders;
    }

    /**
     * @template T
     * @param \Closure(): T $question
     * @return T
     * @throws IssuerException when the package fails to answer
     */
    private function ask(string $provider, \Closure $question): mixed
    {
        try {
            return $question();
        } catch (\Throwable $e) {
            $this->logger->warning('aFina: a document issuer could not answer.', ['provider' => $provider, 'exception' => $e::class]);

            throw new IssuerException("{$provider} could not say whether it issues for this order; the log has the cause.", 0, $e);
        }
    }

    /** @return string the connection of the document the new owner already has, '' when it has none */
    private function assertAssignable(OrderIdentity $order, string $provider): string
    {
        $holders = $this->holders($order);

        if (isset($holders[$provider])) {
            return $holders[$provider];
        }

        if ($holders !== []) {
            throw new IssuerException(implode(', ', array_keys($holders)) . ' has a document of this order or has not finished creating one, so no other service can take it.');
        }

        if ($provider !== IssuerDecision::NOBODY) {
            $issuer = $this->registry->get($provider) ?? throw new IssuerException("{$provider} is not a service that issues documents here; known: "
                . (implode(', ', array_keys($this->registry->all())) ?: 'none') . '.');

            if (!$this->ask($provider, static fn () => $issuer->issuesIn($order->environment))) {
                throw new IssuerException("{$provider} has no connection that issues documents in the {$order->environment} environment.");
            }
        }

        return '';
    }

    /**
     * Writes a decision unless the order is assigned already; the stored row wins.
     *
     * @param array<string, mixed> $decision
     * @return object|array<string, mixed> the stored row, or the decision when nothing is stored
     */
    private function store(OrderIdentity $order, array $decision, string $provider, string $connectionId, string $actor, bool $new): object|array
    {
        $db = $this->db();
        $now = Carbon::now();

        if ($decision['state'] === '') {
            $db->table(self::TABLE)->where($order->toArray())->where('state', '!=', IssuerAssignment::ASSIGNED)->delete();

            return $this->row($order) ?? $decision;
        }

        $values = $this->stored(self::values($decision) + ['updated_at' => $now]);

        if ($decision['state'] === IssuerAssignment::ASSIGNED) {
            $mine = $decision['provider'] === $provider;
            $values = [
                'connection_id' => $mine && $decision['connection_id'] === '' ? $connectionId : $decision['connection_id'],
                'assigned_by' => $actor,
                'assigned_at' => $now,
            ] + EventTime::columns('claimed_at', $mine ? $now : null, EventTime::LATER) + $values;
        }

        // One statement with its own commit: of two workers one inserts, the other waits for it and takes its row.
        $first = $new && $db->table(self::TABLE)->insertOrIgnore($values + $order->toArray() + ['id' => (string) Str::uuid(), 'created_at' => $now]) === 1
            && $values['state'] === IssuerAssignment::ASSIGNED;
        $decided = false;
        $row = $db->transaction(function () use ($db, $order, $values, &$decided) {
            $row = $this->row($order, true);
            $decided = $row !== null && $row->state !== IssuerAssignment::ASSIGNED && $values['state'] === IssuerAssignment::ASSIGNED;

            if ($row === null || $row->state === IssuerAssignment::ASSIGNED) {
                return $row;
            }

            $db->table(self::TABLE)->where('id', $row->id)->update($values);

            return $this->row($order);
        }, 3);

        if ($row === null) {
            // Removed since it was read (the last service was disconnected): the park's recheck asks again.
            return self::unresolved(IssuerDecision::CHECK_FAILED, 'The decision changed while it was read.') + ['country' => null];
        }

        // Also the first decision: a refund of the order may wait for it without a claim of its own.
        if ($decided || $first) {
            $this->wake($order->issuerSubject(), others: true);
        }

        return $row;
    }

    /**
     * Remembers what the asking service is told, under the row lock, so a reassignment sees every answer given before
     * it: the owner may write to its service from now on, and the delivery of another one ends without issuing.
     */
    private function answered(object $seen, string $provider, string $connectionId): object
    {
        $db = $this->db();

        return $db->transaction(function () use ($db, $seen, $provider, $connectionId) {
            $row = $db->table(self::TABLE)->where('id', $seen->id)->lockForUpdate()->first() ?? $seen;
            $now = Carbon::now();

            if ($row->provider === $provider) {
                $row->connection_id = $row->connection_id === '' ? $connectionId : $row->connection_id;
                $db->table(self::TABLE)->where('id', $row->id)->update(EventTime::columns('claimed_at', $now, EventTime::LATER)
                    + ['connection_id' => $row->connection_id, 'updated_at' => $now]);
            } elseif (CurrentDelivery::id() !== null) {
                $db->table(self::SKIPS)->insertOrIgnore(['issuer_id' => $row->id, 'delivery_id' => CurrentDelivery::id()]);
            }

            return $row;
        }, 3);
    }

    /** @param array<string, mixed> $row a stored row or a decision of resolve() */
    private function decision(OrderIdentity $order, string $provider, array $row): IssuerDecision
    {
        $assigned = $row['state'] === IssuerAssignment::ASSIGNED;
        $owner = $assigned ? (string) $row['provider'] : '';
        $status = !$assigned ? IssuerDecision::UNRESOLVED : ($owner === $provider ? IssuerDecision::MINE : IssuerDecision::OTHER);
        $message = match (true) {
            !$assigned => (string) $row['reason'],
            $owner === IssuerDecision::NOBODY => 'An operator decided that no service issues documents for this order.',
            $row['rule'] === IssuerDecision::REQUIRED => "{$owner} has to issue the documents of this order by law: {$row['reason']}",
            default => "{$owner} issues the documents of this order.",
        };

        return new IssuerDecision($status, $order, $provider, $owner, (string) $row['connection_id'], (string) $row['rule'],
            $row['country'] === null ? null : (string) $row['country'], (string) $row['code'], $message,
            isset($row['rules_revision']) ? (int) $row['rules_revision'] : null);
    }

    /** @return array<string, mixed> */
    private static function assigned(string $provider, string $rule, string $connectionId = ''): array
    {
        return ['state' => IssuerAssignment::ASSIGNED, 'provider' => $provider, 'connection_id' => $connectionId, 'rule' => $rule,
            'code' => null, 'reason' => null, 'providers' => null, 'rules_revision' => null];
    }

    /** @return array<string, mixed> */
    private static function unresolved(string $code, string $reason): array
    {
        return ['state' => IssuerAssignment::UNRESOLVED, 'provider' => '', 'connection_id' => '', 'rule' => '',
            'code' => $code, 'reason' => SecretMask::redact($reason, 500), 'providers' => null, 'rules_revision' => null];
    }

    /** @return array<string, mixed> */
    private static function notReady(): array
    {
        return self::unresolved(IssuerDecision::NOT_READY, 'The aFina migrations have not run; the order waits for them.') + ['country' => null];
    }

    /**
     * @param array<string, mixed> $decision
     * @return array<string, mixed> as stored
     */
    private static function values(array $decision): array
    {
        return ['providers' => $decision['providers'] === null ? null : json_encode($decision['providers'])] + $decision;
    }

    private function rules(string $environment): IssuerRules
    {
        return IssuerRules::fromConfig($this->rulesAt($environment, null, false)->setting, $environment, array_keys($this->registry->all()));
    }

    private function rulesAt(string $environment, ?\DateTimeInterface $at, bool $record): IssuerRuleVersion
    {
        $rules = ($this->rules)($environment, $at, $record);

        return $rules instanceof IssuerRuleVersion ? $rules : new IssuerRuleVersion(null, $rules);
    }

    /** When the order took place, for the rules in force then; null when it cannot be read. */
    private static function orderTime(OrderSnapshot $order): ?\DateTimeInterface
    {
        try {
            return $order->createdAt === '' ? null : new \DateTimeImmutable($order->createdAt);
        } catch (\Exception) {
            return null;
        }
    }

    /**
     * The values without the columns of the version of the rules while their migration has not run.
     *
     * @param array<string, mixed> $values
     * @return array<string, mixed>
     */
    private function stored(array $values): array
    {
        foreach (['rules_revision' => self::TABLE, 'from_rules_revision' => self::ACTIONS] as $column => $table) {
            if (array_key_exists($column, $values) && !($this->columns[$column] ??= $this->db()->getSchemaBuilder()->hasColumn($table, $column))) {
                unset($values[$column]);
            }
        }

        return $values;
    }

    private function registered(string $provider): void
    {
        if ($this->registry->get($provider) === null) {
            throw new IssuerException("{$provider} is not registered in IssuerRegistry.");
        }
    }

    private function row(OrderIdentity $order, bool $lock = false): ?object
    {
        return $this->db()->table(self::TABLE)->where($order->toArray())->when($lock, static fn ($q) => $q->lockForUpdate())->first();
    }

    /**
     * A missed wake is not lost: a parked delivery checks again by itself.
     *
     * @param bool $others not the delivery that claims: it gets the decision as its answer
     */
    private function wake(Subject $subject, bool $others = false): int
    {
        try {
            return Parking::wakeKey($this->db(), $subject->key(), Carbon::now(), others: $others);
        } catch (\Throwable $e) {
            $this->logger->warning('aFina could not wake the deliveries that wait for a document issuer.', ['exception' => $e::class]);

            return 0;
        }
    }

    private function installed(): bool
    {
        return $this->db()->getSchemaBuilder()->hasTable(self::TABLE);
    }

    /** Whether a claim can be kept so that a change of the website's zone does not end it; without that nothing is issued. */
    private function claimable(): bool
    {
        return $this->claimable = $this->claimable || $this->installed() && $this->db()->getSchemaBuilder()->hasColumn(self::TABLE, 'claimed_ts');
    }

    private function db(): DbConnection
    {
        return DB::connection($this->connection);
    }
}
