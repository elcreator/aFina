<?php

namespace Elcreator\aFina\Operations;

use Illuminate\Support\Facades\DB;

/** Read-only view of recorded operations for packages. Asking OperationRunner instead would record one nobody wants. */
final class OperationQueries
{
    public function __construct(private ?string $connection = null)
    {
    }

    /**
     * Where the operations with these idempotency keys stand; a key that was never used is left out. RUNNING and UNKNOWN
     * may have reached the service, FAILED definitely changed nothing there.
     *
     * @param list<string> $idempotencyKeys
     * @return array<string, OperationState> by key
     */
    public function states(array $idempotencyKeys): array
    {
        $states = [];

        foreach (array_chunk(array_values(array_unique($idempotencyKeys)), 500) as $keys) {
            foreach (DB::connection($this->connection)->table('afina_operations')->whereIn('idempotency_key', $keys)->get(['idempotency_key', 'state']) as $row) {
                $states[(string) $row->idempotency_key] = OperationState::from((string) $row->state);
            }
        }

        return $states;
    }
}
