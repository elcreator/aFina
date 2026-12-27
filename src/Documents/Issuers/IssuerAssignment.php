<?php

namespace Elcreator\aFina\Documents\Issuers;

use Carbon\Carbon;
use Elcreator\aFina\Support\EventTime;

/** Who issues the documents of an order, as stored. */
final readonly class IssuerAssignment
{
    public const ASSIGNED = 'assigned';
    public const UNRESOLVED = 'unresolved';
    /** Two services hold documents of the order: each keeps its own, nobody issues a new one. */
    public const CONFLICT = 'conflict';

    /**
     * @param string $provider the owner, IssuerDecision::NOBODY, or '' while not assigned
     * @param string $code why it is not assigned, else ''
     * @param string $reason why it is not assigned, or the duty behind the rule `required`; else ''
     * @param list<string> $providers the services that hold documents, for a conflict
     * @param Carbon|null $claimedAt the owner's last claim before a write to its service
     * @param ?int $rulesRevision the version of the rules the decision was made by, see IssuerDecision
     */
    public function __construct(
        public string $id,
        public OrderIdentity $order,
        public string $state,
        public string $provider,
        public string $connectionId,
        public string $rule,
        public ?string $country,
        public string $code,
        public string $reason,
        public array $providers,
        public ?string $assignedBy,
        public ?Carbon $assignedAt,
        public ?Carbon $claimedAt,
        public Carbon $createdAt,
        public ?int $rulesRevision = null,
    ) {
    }

    public function isAssigned(): bool
    {
        return $this->state === self::ASSIGNED;
    }

    /** Why the owner has to issue by law; '' when no duty chose it. */
    public function duty(): string
    {
        return $this->isAssigned() && $this->rule === IssuerDecision::REQUIRED ? $this->reason : '';
    }

    /** @internal */
    public static function fromRow(object $r): self
    {
        $time = static fn (mixed $v) => $v === null ? null : Carbon::parse((string) $v);
        $claimed = EventTime::read($r, 'claimed_at', EventTime::LATER);
        $providers = json_decode((string) $r->providers, true);

        return new self((string) $r->id, new OrderIdentity((string) $r->environment, (string) $r->source, (string) $r->local_id, (string) $r->local_type),
            (string) $r->state, (string) $r->provider, (string) $r->connection_id, (string) $r->rule, $r->country === null ? null : (string) $r->country,
            (string) $r->code, (string) $r->reason, is_array($providers) ? array_values(array_map('strval', $providers)) : [],
            $r->assigned_by === null ? null : (string) $r->assigned_by, $time($r->assigned_at), $claimed === null ? null : Carbon::instance($claimed)->setTimezone(date_default_timezone_get()), $time($r->created_at) ?? Carbon::now(),
            isset($r->rules_revision) ? (int) $r->rules_revision : null);
    }
}
