<?php

namespace Elcreator\aFina\Finance\Console;

use Elcreator\aFina\Console\WaitsForSecret;
use Elcreator\aFina\Finance\FinanceException;
use Elcreator\aFina\Finance\Webhooks\PrebindReceipts;
use Elcreator\aFina\Finance\Webhooks\ReceiptProcessor;
use Elcreator\aFina\Finance\Webhooks\ReceiptQuarantine;
use Illuminate\Console\Command;
use Illuminate\Container\Container;

/**
 * Settles stored Finance webhook receipts that are due or whose lease ran out (the scheduled run, without options),
 * after moving those that waited too long for their account binding to `binding_timeout` (PrebindReceipts).
 * With --list, --replay or --dismiss it acts on quarantined receipts instead (ReceiptQuarantine).
 */
class ProcessReceiptsCommand extends Command
{
    use WaitsForSecret;

    protected $signature = 'afina:finance-receipts
        {--limit= : Most receipts to process in this run (default 50), or to list on one page (default 100, at most 500)}
        {--list : List quarantined receipts (metadata only), oldest first, instead of processing}
        {--all : With --list, dismissed receipts too}
        {--after=0 : With --list, start after this receipt id (the cursor the previous page printed)}
        {--replay= : Id of a quarantined receipt to process again now}
        {--dismiss= : Id of a quarantined receipt to close without processing (needs --reason)}
        {--actor= : Who acts, kept on the receipt (default: console)}
        {--reason= : Why the receipt is dismissed}';

    protected $description = 'Process stored aFina Finance webhook receipts into payment facts, or list, replay or dismiss quarantined ones.';

    public function handle(ReceiptProcessor $processor): int
    {
        $quarantine = new ReceiptQuarantine($processor);
        $limit = $this->option('limit') === null ? null : max(1, (int) $this->option('limit'));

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
            if (preg_match('/^[0-9]{1,19}$/D', trim((string) $this->option('after'))) !== 1) {
                $this->error('[afina:finance-receipts] --after is a receipt id from the previous page.');

                return self::FAILURE;
            }

            $page = $quarantine->list(min(ReceiptQuarantine::MAX_LIMIT, $limit ?? 100), (int) trim((string) $this->option('after')), (bool) $this->option('all'));
            $rows = $page['receipts'];

            if ($rows === []) {
                $this->info('[afina:finance-receipts] no quarantined receipts.');

                return self::SUCCESS;
            }

            $this->table(['id', 'status', 'code', 'provider', 'environment', 'event type', 'event id', 'connection', 'quarantined at', 'replays', 'dismissed'],
                array_map(static fn (array $r) => [$r['id'], $r['status'], $r['code'] ?? '', $r['provider'], $r['environment'], $r['event_type'],
                    $r['provider_event_id'], $r['connection_id'], $r['quarantined_at'] ?? '', $r['replays'],
                    $r['dismissed_at'] === null ? '' : "{$r['dismissed_at']} {$r['dismissed_by']}: {$r['dismiss_reason']}"], $rows));

            if ($page['next_after'] !== null) {
                $this->info("[afina:finance-receipts] more: --after={$page['next_after']}");
            }

            return self::SUCCESS;
        }

        $app = Container::getInstance();
        $expired = PrebindReceipts::expire((int) ($app->bound('config')
            ? $app['config']->get('cms.settings.aFina.finance.awaiting_binding_days', PrebindReceipts::DEFAULT_DAYS) : PrebindReceipts::DEFAULT_DAYS));
        $claimed = $processor->processDue($limit ?? 50);
        $this->info("[afina:finance-receipts] processed {$claimed}." . ($expired > 0 ? " {$expired} timed out waiting for the account binding." : ''));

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
