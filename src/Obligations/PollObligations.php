<?php

namespace Elcreator\aFina\Obligations;

use Carbon\Carbon;
use Elcreator\aFina\Events\Timestamp;
use Elcreator\aFina\Reconciliation\ReconciliationQueries;
use Elcreator\aFina\Review\ReviewLink;
use Illuminate\Database\Connection as DbConnection;
use Illuminate\Support\Facades\DB;

/**
 * Whether the accounting service was read back lately: one duty per connection, legal entity and kind of entity whose
 * linked entities were not read for `obligations.poll_stale_days` days, whose last reading failed, or that were never
 * compared. What the service holds is then `unknown`, never taken as agreed; the last successful check is the newest
 * reading of any entity of the group. A group never compared at all is also flagged as a historical gap.
 */
final class PollObligations implements ObligationSource
{
    public const KEY = 'polls';
    public const DEFAULT_STALE_DAYS = 7;

    public function __construct(private int $staleDays = self::DEFAULT_STALE_DAYS, private ?string $connection = null)
    {
        $this->staleDays = max(1, $staleDays);
    }

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return 'aFina::global.obligation_source_polls';
    }

    public function filters(): array
    {
        return ['entity', 'connection', 'environment'];
    }

    public function counts(ObligationScope $scope): array
    {
        $n = count($this->groups($scope));

        return $n === 0 ? [] : [ObligationState::UNKNOWN => $n];
    }

    public function page(ObligationScope $scope, int $page): ObligationPage
    {
        if (!in_array(ObligationState::UNKNOWN, $scope->states(), true)) {
            return new ObligationPage([]);
        }

        $groups = $this->groups($scope);
        $size = self::PAGE_SIZE;
        $slice = array_slice($groups, (max(1, $page) - 1) * $size, $size);

        return new ObligationPage(array_map(fn (array $g) => $this->obligation($g), $slice), count($groups) > max(1, $page) * $size);
    }

    public function find(string $ref, ObligationScope $scope): ?Obligation
    {
        foreach ($this->groups(new ObligationScope(now: $scope->now)) as $group) {
            if ($group['ref'] === $ref) {
                return $this->obligation($group);
            }
        }

        return null;
    }

    /** @return list<array<string, mixed>> the groups with something to look at, longest unread first */
    private function groups(ObligationScope $scope): array
    {
        $db = $this->db();

        if (!$db->getSchemaBuilder()->hasTable(ReconciliationQueries::RECORDS)) {
            return [];
        }

        $cut = Timestamp::format(Carbon::instance($scope->now)->subDays($this->staleDays));
        // created_at is in the application's time zone, checked_at in UTC.
        $created = Carbon::instance($scope->now)->subDays($this->staleDays)->setTimezone(date_default_timezone_get())->format('Y-m-d H:i:s');
        $query = $db->table(ReconciliationQueries::RECORDS)->whereNotNull('local_id');

        foreach (['entity' => 'organization', 'connection' => 'connection_id', 'environment' => 'environment'] as $name => $column) {
            if (($value = $scope->filter($name)) !== null) {
                $query->where($column, $value);
            }
        }

        $rows = $query->groupBy('provider', 'connection_id', 'environment', 'organization', 'entity_type')->selectRaw(
            'provider, connection_id, environment, organization, entity_type, count(*) as linked,'
            . ' sum(case when checked_at is null and created_at < ? then 1 else 0 end) as never,'
            . ' sum(case when failure is not null then 1 else 0 end) as failing,'
            // checked_at is RFC 3339 text and created_at a timestamp: read apart, as one column of both cannot be built on
            // PostgreSQL nor ordered as text, and joined below in the format of checked_at.
            . ' min(case when checked_at is not null and (failure is not null or checked_at < ?) then checked_at end) as oldest_checked,'
            . ' min(case when checked_at is null and (failure is not null or created_at < ?) then created_at end) as oldest_created,'
            . ' sum(case when checked_at is not null and checked_at < ? then 1 else 0 end) as stale,'
            . ' max(checked_at) as last_ok',
            [$created, $cut, $created, $cut],
        )->get()->all();

        $groups = [];

        foreach ($rows as $r) {
            if ((int) $r->never + (int) $r->failing + (int) $r->stale === 0) {
                continue;
            }

            $groups[] = [
                'provider' => (string) $r->provider, 'connection' => (string) $r->connection_id, 'environment' => (string) $r->environment,
                'entity' => (string) $r->organization, 'type' => (string) $r->entity_type, 'linked' => (int) $r->linked, 'never' => (int) $r->never,
                'failing' => (int) $r->failing, 'stale' => (int) $r->stale, 'last_ok' => $r->last_ok === null ? null : (string) $r->last_ok,
                // The moment its oldest problem goes back to: the same while the problem lasts, however many others were read
                // meanwhile, and new once that entity was read, so a statement about one gap does not cover a later one,
                // not even one that begins on the same day.
                'ref' => hash('sha1', implode("\n", [$r->provider, $r->connection_id, $r->environment, $r->organization, $r->entity_type, $this->oldest($r)])),
            ];
        }

        usort($groups, static fn (array $a, array $b) => [$a['last_ok'] ?? '', $a['ref']] <=> [$b['last_ok'] ?? '', $b['ref']]);

        return $groups;
    }

    /** The moment the oldest problem of a group goes back to, as RFC 3339 UTC. */
    private function oldest(object $r): string
    {
        $created = $r->oldest_created === null ? null : Timestamp::format(Carbon::parse((string) $r->oldest_created));
        $checked = $r->oldest_checked === null ? null : (string) $r->oldest_checked;

        return (string) min(array_filter([$checked, $created], static fn (?string $v) => $v !== null) ?: ['']);
    }

    /** @param array<string, mixed> $g */
    private function obligation(array $g): Obligation
    {
        $flags = [Obligation::FLAG_STALE_POLL];
        $g['last_ok'] === null || $g['never'] > 0 ? $flags[] = Obligation::FLAG_HISTORICAL_GAP : null;

        return new Obligation(
            source: self::KEY,
            ref: $g['ref'],
            kind: 'poll_stale',
            title: 'aFina::global.obligation_poll',
            state: ObligationState::UNKNOWN,
            origin: 'aFina::global.obligation_origin_poll',
            titleParams: ['provider' => $g['provider'], 'type' => $g['type']],
            legalEntity: $g['entity'] === '' ? null : $g['entity'],
            connectionId: $g['connection'] === '' ? null : $g['connection'],
            provider: $g['provider'],
            environment: $g['environment'],
            lastCheckedAt: $g['last_ok'],
            flags: $flags,
            links: [new ReviewLink('aFina::global.obligation_link_connections', '?tab=connections'), new ReviewLink('aFina::global.obligation_link_reviews', '?tab=reviews&source=reconciliation')],
            remedy: 'aFina::global.obligation_remedy_poll',
            details: ['entity_type' => $g['type'], 'linked' => $g['linked'], 'never_read' => $g['never'], 'failed_last_read' => $g['failing'], 'not_read_for_days' => $this->staleDays,
                'unread' => $g['stale']],
        );
    }

    private function db(): DbConnection
    {
        return DB::connection($this->connection);
    }
}
