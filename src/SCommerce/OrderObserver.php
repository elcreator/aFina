<?php

namespace Elcreator\aFina\SCommerce;

use Illuminate\Support\Facades\Log;

/**
 * Model-event listener for sOrder and, with $orderIdColumn set, for sOrderPayment (re-reads the parent order).
 * Registered as a closure, not by class name, so no container resolves it. A failure never breaks the source write: the scan recovers it.
 */
final class OrderObserver
{
    public function __construct(
        private OrderIngest $ingest,
        private SCommerceAdapter $adapter,
        private ?string $orderIdColumn = null,
    ) {
    }

    public function __invoke(object $model): void
    {
        $this->run($model);
    }

    private function run(object $model): void
    {
        try {
            $row = $this->orderIdColumn === null
                ? $model->getAttributes()
                : $this->adapter->row((string) $model->getAttribute($this->orderIdColumn));

            if ($row !== null) {
                $this->ingest->ingest($row);
            }
        } catch (\Throwable $e) {
            try {
                Log::warning('aFina could not record a sCommerce order change; the scan will retry.', ['exception' => $e::class]);
            } catch (\Throwable) {
                // Logging must not break the order write either.
            }
        }
    }
}
