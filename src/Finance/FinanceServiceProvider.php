<?php

namespace Elcreator\aFina\Finance;

use Elcreator\aFina\Finance\Console\ProcessReceiptsCommand;
use Elcreator\aFina\Finance\Payments\ConnectionTester;
use Elcreator\aFina\Finance\Payments\PaymentInitiator;
use Elcreator\aFina\Finance\Payments\PaymentJournal;
use Elcreator\aFina\Finance\Webhooks\ReceiptProcessor;
use Elcreator\aFina\Finance\Webhooks\WebhookReceiver;
use EvolutionCMS\ServiceProvider;

/**
 * Finance composition, discovered on its own: the kernel provider never
 * references Finance. Provider packages call
 * `app(ProviderRegistry::class)->registerProvider($manifest, $class)` from their
 * own provider; nothing is enabled or contacted at boot. Internal payment sources
 * register with `registerInternalSource($id)` and record through InternalPayments.
 */
class FinanceServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(ProviderRegistry::class);
        $this->app->singleton(PaymentJournal::class);
        $this->app->singleton(ReceiptProcessor::class);
        $this->app->singleton(WebhookReceiver::class);
        $this->app->singleton(PaymentInitiator::class);
        $this->app->singleton(ConnectionTester::class);
        $this->app->singleton(InternalPayments::class);
    }

    public function boot(): void
    {
        require __DIR__ . '/routes.php';
        $this->commands([ProcessReceiptsCommand::class]);
    }
}
