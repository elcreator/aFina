<?php

namespace Elcreator\aFina\SCommerce\Console;

use Elcreator\aFina\SCommerce\OrderBackfill;
use Elcreator\aFina\SCommerce\OrderBackfillException;
use Elcreator\aFina\SCommerce\OrderBackfillFilter;
use Illuminate\Console\Command;

/**
 * Sends orders that existed before aFina (OrderBackfill), the same service the manager module and
 * the `afina.scommerce.backfill.run` tool use. The run itself is a background job of `afina:jobs:drain`.
 */
class BackfillCommand extends Command
{
    protected $signature = 'afina:scommerce:backfill
        {--from= : First creation day, YYYY-MM-DD}
        {--to= : Last creation day, YYYY-MM-DD}
        {--status=* : Only orders with this sCommerce status code (repeat or comma-separate)}
        {--id=* : Only these order ids (repeat or comma-separate)}
        {--dry-run : Count the orders and list the consumers, send nothing}
        {--show : Show the current or last run}
        {--cancel : Cancel the running backfill}
        {--retry-failed : Send again only the orders the last backfill could not send}
        {--reason= : Why, kept with the run}
        {--force : Start without asking}';

    protected $description = 'Send sCommerce orders that existed before aFina to the subscribed consumers, once.';

    public function handle(OrderBackfill $backfill): int
    {
        try {
            if ($this->option('show')) {
                return $this->show($backfill->status());
            }

            if ($this->option('cancel')) {
                return $this->show($backfill->cancel('cli', trim((string) $this->option('reason'))));
            }

            if ($this->option('retry-failed')) {
                if ($this->option('dry-run')) {
                    $preview = $backfill->previewRetry();
                    $this->info(sprintf('[afina:scommerce:backfill] %d failed orders would be sent again (ids: %s); nothing queued.', $preview['orders'], implode(', ', $preview['ids'])));

                    return self::SUCCESS;
                }

                $failed = $backfill->status()['failed'] ?? [];

                if ($failed !== [] && !$this->option('force') && !$this->confirm(sprintf('Send OrderCreated (backfill: true) again for the %d failed orders?', count($failed)))) {
                    $this->line('[afina:scommerce:backfill] nothing sent.');

                    return self::SUCCESS;
                }

                return $this->show($backfill->retryFailed('cli', trim((string) $this->option('reason'))));
            }

            $filter = OrderBackfillFilter::fromInput(['from' => $this->option('from'), 'to' => $this->option('to'),
                'status' => self::split($this->option('status')), 'id' => self::split($this->option('id'))]);
            $preview = $backfill->preview($filter);
            $consumers = array_map(static fn (array $c) => $c['consumer'] . ($c['environment'] === 'live' ? '' : " ({$c['environment']})"), $preview['consumers']);

            $this->info(sprintf('[afina:scommerce:backfill] %d orders up to id %d not sent yet%s.', $preview['orders'], $preview['upper_id'],
                $preview['baseline'] === null ? ' (no scan baseline: up to the highest id now)' : ''));
            $this->line('[afina:scommerce:backfill] consumers: ' . ($consumers === [] ? 'none' : implode(', ', $consumers)));

            if ($this->option('dry-run') || $preview['orders'] === 0) {
                return self::SUCCESS;
            }

            if (!$this->option('force') && !$this->confirm('Send OrderCreated (backfill: true) for these orders to every consumer listed?')) {
                $this->line('[afina:scommerce:backfill] nothing sent.');

                return self::SUCCESS;
            }

            return $this->show($backfill->start($filter, 'cli', trim((string) $this->option('reason'))));
        } catch (\InvalidArgumentException|OrderBackfillException $e) {
            $this->error('[afina:scommerce:backfill] ' . $e->getMessage());

            return self::FAILURE;
        }
    }

    /** @param array<string, mixed>|null $state */
    private function show(?array $state): int
    {
        if ($state === null) {
            $this->line('[afina:scommerce:backfill] no backfill has run.');

            return self::SUCCESS;
        }

        $this->info(sprintf('[afina:scommerce:backfill] %s: %d of %d orders (%d%%), %d published, %d errors; job %s.',
            $state['status'], $state['done'], $state['total'], $state['percent'], $state['published'], $state['errors'], (string) $state['job_id']));

        if ($state['failed'] !== [] || $state['failed_overflow'] > 0) {
            $this->warn(sprintf('[afina:scommerce:backfill] failed orders: %s%s; --retry-failed sends them again.',
                implode(', ', array_map(static fn ($id, $class) => "{$id} ({$class})", array_keys($state['failed']), $state['failed'])),
                $state['failed_overflow'] > 0 ? sprintf(' and %d more not listed (only a full backfill sends those)', $state['failed_overflow']) : ''));
        }

        if ($state['error'] !== null) {
            $this->warn('[afina:scommerce:backfill] ' . $state['error']);
        }

        if ($state['active']) {
            $this->line('[afina:scommerce:backfill] afina:jobs:drain runs it from the CMS scheduler; --show reports progress.');
        }

        return self::SUCCESS;
    }

    /** @return list<string> */
    private static function split(mixed $values): array
    {
        $out = [];

        foreach ((array) $values as $value) {
            array_push($out, ...explode(',', (string) $value));
        }

        return $out;
    }
}
