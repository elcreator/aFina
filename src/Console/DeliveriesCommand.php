<?php

namespace Elcreator\aFina\Console;

use Elcreator\aFina\Delivery\DeliveryException;
use Elcreator\aFina\Delivery\DeliveryOperations;
use Elcreator\aFina\Delivery\Subject;
use Elcreator\aFina\Events\SubscriptionRegistry;
use Illuminate\Console\Command;

/**
 * Operator actions on waiting deliveries from the shell: retry one now, retry every delivery with an
 * error or park code, or wake the deliveries of a subject. Recorded in afina_delivery_actions with
 * --actor and --reason, like the manager module and the MCP tools.
 */
class DeliveriesCommand extends Command
{
    protected $signature = 'afina:deliveries
        {action : retry-now, retry (every delivery with --code) or wake (by --subject)}
        {--delivery= : Delivery id, for retry-now}
        {--code= : Error or park code, such as AWAITING_PAYMENT_RECORD, for retry}
        {--subject= : source:entity_type:entity_id, such as scommerce:order:42; required for wake, a filter for retry}
        {--consumer= : Only this consumer}
        {--environment= : Only consumers of this environment registered in this process, for retry}
        {--actor= : Who asks (recorded in the audit)}
        {--reason= : Why (recorded in the audit)}';

    protected $description = 'Retry waiting or failed aFina deliveries now, by delivery, error code or subject.';

    public function handle(DeliveryOperations $operations, SubscriptionRegistry $subscriptions): int
    {
        $actor = (string) $this->option('actor');
        $reason = (string) $this->option('reason');
        $consumer = trim((string) $this->option('consumer'));
        $consumer = $consumer === '' ? null : $consumer;

        try {
            $subject = trim((string) $this->option('subject')) === '' ? null : Subject::parse((string) $this->option('subject'));

            switch ((string) $this->argument('action')) {
                case 'retry-now':
                    $changed = $operations->retryNow(trim((string) $this->option('delivery')), $actor, $reason);
                    $this->info('[afina:deliveries] ' . ($changed ? 'due now.' : 'already due; nothing changed.'));
                    break;

                case 'retry':
                    $environment = $this->option('environment');
                    $consumers = $environment === null ? ($consumer === null ? null : [$consumer])
                        : DeliveryOperations::consumersIn($subscriptions, (string) $environment, $consumer);
                    $count = $operations->retryCode((string) $this->option('code'), $actor, $reason, $consumers, $subject);
                    $this->info("[afina:deliveries] retried {$count}.");
                    break;

                case 'wake':
                    if ($subject === null) {
                        throw new \InvalidArgumentException('wake needs --subject=source:entity_type:entity_id.');
                    }

                    $count = $operations->wake($subject, $actor, $reason, $consumer);
                    $this->info("[afina:deliveries] woke {$count}.");
                    break;

                default:
                    throw new \InvalidArgumentException('The action is retry-now, retry or wake.');
            }
        } catch (\InvalidArgumentException|DeliveryException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
