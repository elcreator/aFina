<?php

namespace Elcreator\aFina\SCommerce\Payments;

use Illuminate\Console\Command;

/** Adds a sCommerce payment method backed by an aFina payment connection; repeating it changes nothing. */
class AddPaymentMethodCommand extends Command
{
    protected $signature = 'afina:scommerce-payment-method
        {connection : aFina connection id or public id}
        {method : Method code the provider offers, e.g. card or paypal}
        {--inactive : Create the row switched off}
        {--position= : List position; default after the last method}
        {--title= : English title; default from the method code}';

    protected $description = 'Add a sCommerce payment method from an aFina payment connection (idempotent).';

    public function handle(PaymentMethodCatalog $catalog): int
    {
        $options = ['active' => !$this->option('inactive')];

        if ($this->option('position') !== null) {
            $options['position'] = (int) $this->option('position');
        }

        if (is_string($this->option('title')) && trim($this->option('title')) !== '') {
            $options['title'] = ['en' => trim($this->option('title'))];
        }

        try {
            $row = $catalog->add((string) $this->argument('connection'), (string) $this->argument('method'), $options);
        } catch (\InvalidArgumentException $e) {
            $this->error('[afina:scommerce-payment-method] ' . $e->getMessage());

            return self::FAILURE;
        }

        $this->info(sprintf('[afina:scommerce-payment-method] %s %s (id %d, %s).', $row['created'] ? 'created' : 'exists', $row['key'], $row['id'], $row['active'] ? 'active' : 'inactive'));

        return self::SUCCESS;
    }
}
