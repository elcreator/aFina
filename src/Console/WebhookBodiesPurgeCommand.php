<?php

namespace Elcreator\aFina\Console;

use Carbon\Carbon;
use Elcreator\aFina\Webhooks\WebhookReceipts;
use Illuminate\Console\Command;

/**
 * Drops the stored bodies of connector webhook receipts older than `webhooks.body_retention_hours` (default 24), so
 * a token or personal data in a body never outlives the retries it was kept for. Hashes, sizes and states stay.
 * Scheduled hourly through the CMS scheduler; safe to run by hand or twice at once.
 */
class WebhookBodiesPurgeCommand extends Command
{
    protected $signature = 'afina:webhooks:purge-bodies {--limit=1000 : Most receipts to clear per batch}';

    protected $description = 'Drop stored connector webhook bodies older than webhooks.body_retention_hours.';

    public function handle(WebhookReceipts $receipts): int
    {
        $hours = max(1, (int) $this->laravel['config']->get('cms.settings.aFina.webhooks.body_retention_hours', 24));
        $before = Carbon::now()->subHours($hours);
        $limit = max(1, (int) $this->option('limit'));
        $total = 0;

        do {
            $cleared = $receipts->purgeBodies($before, $limit);
            $total += $cleared;
        } while ($cleared === $limit);

        $this->info(sprintf('[afina:webhooks:purge-bodies] cleared %d bodies older than %d h.', $total, $hours));

        return self::SUCCESS;
    }
}
