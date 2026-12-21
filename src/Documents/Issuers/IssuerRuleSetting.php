<?php

namespace Elcreator\aFina\Documents\Issuers;

use Elcreator\aFina\Settings\SettingChanges;
use Elcreator\aFina\Settings\SettingClock;
use Elcreator\aFina\Settings\SettingDecision;
use Elcreator\aFina\Settings\SettingException;
use Elcreator\aFina\Settings\SettingHistory;
use Elcreator\aFina\Settings\SettingImpact;
use Elcreator\aFina\Settings\SettingImpactSource;
use Elcreator\aFina\Settings\SettingKey;
use Elcreator\aFina\Settings\SettingKind;
use Elcreator\aFina\Settings\SettingRecorder;
use Elcreator\aFina\Settings\SettingRevision;
use Elcreator\aFina\Settings\SettingState;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\DB;

/**
 * The rules for who issues invoices as a versioned setting: one per environment, the whole ordered list as its value,
 * stored where {@see IssuerRuleStore} keeps it. The own list of an environment is changed here; while the environment
 * uses the config file the setting is FILE and is copied before it is changed.
 *
 * Which version decides an order: one asked for the first time, the version in force at the order's time; one that
 * waits for a decision, the rules of now (a change of them is one of the answers it waits for); an order with a
 * service keeps it and the version it was decided by (DocumentIssuers).
 */
final class IssuerRuleSetting implements SettingKind, SettingImpactSource
{
    public const KIND = 'document_issuers';
    /** The workflow named in the impact of a change. */
    public const WORKFLOW = 'document_issuers';

    /** @var \Closure(): SettingChanges */
    private \Closure $changes;

    /** @param ?\Closure(): SettingChanges $changes lazily, as SettingChanges knows this kind; null: from the container */
    public function __construct(private IssuerRuleStore $store, private SettingHistory $history, private SettingRecorder $recorder, ?\Closure $changes = null)
    {
        $this->changes = $changes ?? static fn () => Container::getInstance()->make(SettingChanges::class);
    }

    public static function key(string $environment): SettingKey
    {
        return new SettingKey(self::KIND, 'rules', $environment);
    }

    public function kind(): string
    {
        return self::KIND;
    }

    public function read(SettingKey $key, bool $lock = false): SettingState
    {
        return $this->store->current($key->environment, $lock);
    }

    public function validate(SettingKey $key, mixed $value, SettingState $current, bool $remote): mixed
    {
        if (!in_array($key->environment, ['live', 'test'], true) || $key->id !== 'rules' || $key->connectionId !== '') {
            throw new SettingException(SettingException::INVALID, 'The rules for who issues invoices are set for live or test.', $key);
        }

        if ($value !== null && !is_array($value)) {
            throw new SettingException(SettingException::INVALID, 'The rules are a list.', $key);
        }

        try {
            return $this->store->check($key->environment, $this->store->readValue($current->value, $current->managedBy, $key->environment), $value);
        } catch (\InvalidArgumentException $e) {
            throw new SettingException(SettingException::INVALID, $e->getMessage(), $key);
        }
    }

    public function write(SettingKey $key, mixed $value, SettingState $current, SettingDecision $decision): void
    {
        if (!$this->store->write($key->environment, $value, $current->version, 'decision', $decision)) {
            throw new SettingException(SettingException::STALE, 'Somebody changed the rules meanwhile.', $key);
        }
    }

    /** Orders that wait for a decision are decided by the new rules at once. */
    public function applied(SettingKey $key, SettingDecision $decision): void
    {
        $this->store->wake($key->environment);
    }

    public function watched(): iterable
    {
        return [self::key('live'), self::key('test')];
    }

    public function impact(SettingKey $key, array $diff): ?array
    {
        if ($key->kind !== self::KIND) {
            return null;
        }

        $count = fn (bool $assigned) => $this->store->installed()
            ? DB::table('afina_document_issuers')->where('environment', $key->environment)->where('state', $assigned ? '=' : '!=', IssuerAssignment::ASSIGNED)->count()
            : 0;

        return [
            new SettingImpact(SettingImpact::NEW_WORK, SettingImpact::NEW_VERSION, 'aFina::global.issuer_rules_impact_new', null, self::WORKFLOW),
            new SettingImpact(SettingImpact::QUEUED, SettingImpact::NEW_VERSION, 'aFina::global.issuer_rules_impact_waiting', $count(false), self::WORKFLOW),
            new SettingImpact(SettingImpact::QUEUED, SettingImpact::KEEPS_VERSION, 'aFina::global.issuer_rules_impact_queued', null, self::WORKFLOW),
            new SettingImpact(SettingImpact::ISSUED, SettingImpact::KEEPS_VERSION, 'aFina::global.issuer_rules_impact_assigned', $count(true), self::WORKFLOW),
        ];
    }

    /**
     * The rules that decide an order of the environment.
     *
     * @param ?\DateTimeInterface $at the order's time; null (or later than now): the rules of now
     * @param bool $record bring the history up to date first and apply due plans; false writes nothing, for a page
     */
    public function inForce(string $environment, ?\DateTimeInterface $at = null, bool $record = false): IssuerRuleVersion
    {
        $key = self::key($environment);

        if (!$this->history->installed() || !$this->store->installed()) {
            return new IssuerRuleVersion(null, $this->store->setting($environment));
        }

        $now = SettingClock::now();
        $at = $at !== null && $at <= $now ? $at : null;

        if ($record) {
            ($this->changes)()->activateDue();
            // The row first, outside the transaction: concurrent first claims then queue on its lock; a deadlock is retried.
            $this->store->ensureRow($environment);
            DB::connection()->transaction(fn () => $this->recorder->observe($key, $this->store->current($environment, true)), 3);
        }

        foreach ($this->history->open($key) as $change) {
            if ($change->changes($key) && $change->effectiveAt !== null && $change->effectiveAt <= ($at ?? $now)) {
                return new IssuerRuleVersion(null, null, review: IssuerDecision::RULES_PLAN_OPEN);
            }
        }

        $current = $this->store->current($environment);
        $inUse = IssuerRuleStore::settingOf($current->value, $current->managedBy, $environment);
        $latest = $this->history->latest($key);

        // Nothing recorded: the environment never had rules, or for a page the history is behind.
        if ($latest === null || (!$record && !$this->recorder->isCurrent($key, $current))) {
            return new IssuerRuleVersion($latest === null && $current->value === null ? 0 : null, $inUse);
        }

        $version = $at === null ? $latest : $this->history->at($key, $at);
        $basis = $at === null ? IssuerRuleVersion::CURRENT : IssuerRuleVersion::IN_FORCE;

        if ($version === null) {
            $first = $this->history->revision($key, 1) ?? $latest;

            // Recorded as a change from nothing: before it the environment had no rules.
            if ($first->diff !== null && $first->revision === 1) {
                return new IssuerRuleVersion(0, null, IssuerRuleVersion::IN_FORCE);
            }

            [$version, $basis] = [$first, IssuerRuleVersion::ASSUMED];
        }

        try {
            $value = ($this->changes)()->real($version, $current);
        } catch (SettingException) {
            return new IssuerRuleVersion(null, null, review: IssuerDecision::RULES_GONE);
        }

        return new IssuerRuleVersion($version->revision, IssuerRuleStore::settingOf($value, $version->managedBy, $environment), $basis);
    }

    /** The rules of a version, for showing which rule decided an order; null when the version is not kept. */
    public function rulesOf(string $environment, int $revision): ?IssuerRules
    {
        if ($revision === 0) {
            return $this->store->readValue(null, SettingState::MANAGER, $environment);
        }

        $version = $this->history->installed() ? $this->history->revision(self::key($environment), $revision) : null;

        return $version === null ? null : $this->store->readValue($version->value, $version->managedBy, $environment);
    }

    /**
     * The versions of the environment's rules, newest first.
     *
     * @return list<SettingRevision>
     */
    public function versions(string $environment, int $limit = 20): array
    {
        return $this->history->installed() ? $this->history->revisions(self::key($environment), $limit) : [];
    }
}
