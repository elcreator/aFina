<?php

namespace Elcreator\aFina\Finance\Console;

use Elcreator\aFina\Finance\FinanceException;
use Elcreator\aFina\Finance\Webhooks\ReceiptProcessor;
use Elcreator\aFina\Finance\Webhooks\ReceiptQuarantine;
use Illuminate\Console\Command;

/**
 * Settles stored Finance webhook receipts that are due or whose lease ran out (the scheduled run, without options).
 * With --list, --replay or --dismiss it acts on quarantined receipts instead (ReceiptQuarantine).
 */
class ProcessReceiptsCommand extends Command
{
    protected $signature = 'afina:finance-receipts
        {--limit=50 : Most receipts to process in this run, or to list}
        {--list : List quarantined receipts (metadata only) instead of processing}
        {--all : With --list, dismissed receipts too}
        {--replay= : Id of a quarantined receipt to process again now}
        {--dismiss= : Id of a quarantined receipt to close without processing (needs --reason)}
        {--actor= : Who acts, kept on the receipt (default: console)}
        {--reason= : Why the receipt is dismissed}';

    protected $description = 'Process stored aFina Finance webhook receipts into payment facts, or list, replay or dismiss quarantined ones.';

    public function handle(ReceiptProcessor $processor): int
    {
        $quarantine = new ReceiptQuarantine($processor);
        $limit = max(1, (int) $this->option('limit'));

        try {
            if ($this->option('replay') !== null) {
                $id = self::id((string) $this->option('replay'));
                $after = $quarantine->replay($id, (string) $this->option('actor'));
                $this->info("[afina:finance-receipts] receipt {$id} replayed: {$after['status']}" . ($after['code'] === null ? '.' : " ({$after['code']})."));

                return self::SUCCESS;
            }

            if ($this->option('dismiss') !== null) {
                $id = self::id((string) $this->option('dismiss'));
                $quarantine->dismiss($id, (string) $this->option('actor'), (string) $this->option('reason'));
                $this->info("[afina:finance-receipts] receipt {$id} dismissed.");

                return self::SUCCESS;
            }
        } catch (FinanceException|\InvalidArgumentException $e) {
            $this->error('[afina:finance-receipts] ' . $e->getMessage());

            return self::FAILURE;
        }

        if ($this->option('list')) {
            $rows = $quarantine->list($limit, 0, (bool) $this->option('all'));

            if ($rows === []) {
                $this->info('[afina:finance-receipts] no quarantined receipts.');

                return self::SUCCESS;
            }

            $this->table(['id', 'status', 'code', 'provider', 'environment', 'event type', 'event id', 'connection', 'quarantined at', 'replays', 'dismissed'],
                array_map(static fn (array $r) => [$r['id'], $r['status'], $r['code'] ?? '', $r['provider'], $r['environment'], $r['event_type'],
                    $r['provider_event_id'], $r['connection_id'], $r['quarantined_at'] ?? '', $r['replays'],
                    $r['dismissed_at'] === null ? '' : "{$r['dismissed_at']} {$r['dismissed_by']}: {$r['dismiss_reason']}"], $rows));

            return self::SUCCESS;
        }

        $claimed = $processor->processDue($limit);
        $this->info("[afina:finance-receipts] processed {$claimed}.");

        return self::SUCCESS;
    }

    private static function id(string $value): int
    {
        if (preg_match('/^[1-9][0-9]{0,18}$/D', trim($value)) !== 1) {
            throw new \InvalidArgumentException('A receipt id is a positive number from --list.');
        }

        return (int) trim($value);
    }
}
