<?php

namespace Elcreator\aFina\Jobs;

use Carbon\Carbon;
use Illuminate\Database\Query\Builder;

/**
 * Row helpers shared by the fallback queue and its worker. Every state change is a conditional
 * UPDATE on the values just read (row locks are not enough: SQLite has none), and every terminal
 * transition goes through settle(), so a pending generation is never lost or run twice.
 */
final class JobTable
{
    public const TABLE = 'afina_jobs';
    public const BACKEND = 'fallback';

    /** The lease columns of a job nobody runs. */
    public const NO_LEASE = ['lease_token' => null, 'lease_until' => null, 'lease_until_ts' => null];

    /** Hash of the complete deduplication scope; unique while the job is active. */
    public static function activeKey(JobRequest $request): ?string
    {
        if ($request->deduplicationKey === '') {
            return null;
        }

        return hash('sha256', json_encode([
            $request->type,
            $request->context->source,
            $request->context->connectionId,
            $request->context->environment,
            (string) $request->principal,
            $request->deduplicationKey,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    public static function hasPending(object $row): bool
    {
        return (int) $row->pending_generation > (int) $row->generation;
    }

    /**
     * Values that end the current generation: the pending generation, if any, takes over the row,
     * its id and its active key; otherwise the row settles in $status and releases the key.
     *
     * @param array<string, mixed> $values outcome columns (result, last_error)
     * @return array<string, mixed>
     */
    public static function settle(object $row, string $status, array $values, Carbon $now): array
    {
        $values += self::NO_LEASE + ['updated_at' => $now];

        if (!self::hasPending($row)) {
            return ['status' => $status, 'active_key' => null] + $values;
        }

        return [
            'status' => JobStatus::QUEUED,
            'generation' => (int) $row->pending_generation,
            'payload' => $row->pending_payload,
            'pending_generation' => 0,
            'pending_payload' => null,
            'attempts' => 0,
            'available_at' => $now,
            'cancel_requested_at' => null,
        ] + $values;
    }

    /**
     * Narrows an UPDATE to the row as it was read.
     *
     * @param list<string> $columns
     */
    public static function guard(Builder $query, object $row, array $columns): Builder
    {
        $query->where('id', $row->id);

        foreach ($columns as $column) {
            $row->{$column} === null ? $query->whereNull($column) : $query->where($column, $row->{$column});
        }

        return $query;
    }

    /** Rebuilds the immutable request of the row's current generation. */
    public static function request(object $row): JobRequest
    {
        $decode = self::decode(...);

        return new JobRequest(
            (string) $row->job_type,
            (int) $row->schema_version,
            $decode($row->payload),
            ExecutionContext::fromArray($decode($row->context)),
            (string) $row->deduplication_key,
            $row->available_at === null ? '' : Carbon::parse($row->available_at)->toIso8601String(),
            RetryPolicy::fromArray($decode($row->retry_policy) + ['max_attempts' => (int) $row->max_attempts]),
            PrincipalReference::parse((string) $row->principal),
        );
    }

    /** @return array<string, mixed> */
    public static function decode(?string $json): array
    {
        return $json === null || $json === '' ? [] : (array) json_decode($json, true, 512, JSON_THROW_ON_ERROR);
    }
}
