<?php

namespace Elcreator\aFina\Manager;

use Elcreator\aFina\Admin\Access;
use Elcreator\aFina\Admin\Operations;
use Illuminate\Container\Container;

/**
 * "How was it paid?" on sCommerce's order page: records a receipt with the method the manager chooses. sCommerce
 * prints what listeners of `sCommerceManagerAddTabEvent` return.
 */
final class OrderReceiptForm
{
    public const EVENT = 'evolution.sCommerceManagerAddTabEvent';

    /** @param string|null $managerUrl the site's absolute manager URL; null reads EVO_MANAGER_URL */
    public function __construct(private Container $app, private ?string $managerUrl = null)
    {
    }

    /**
     * @param array<string, mixed> $params the event's: `currentTab` and `dataInput` with the order as `item`
     * @return array{view: string}|null
     */
    public function render(array $params): ?array
    {
        $order = $params['dataInput']['item'] ?? null;
        $base = OAuthCallback::moduleBase($this->managerUrl);

        if (($params['currentTab'] ?? null) !== 'order' || !is_object($order) || $base === '') {
            return null;
        }

        $ui = new Ui($this->app->bound('translator') ? $this->app->make('translator') : null, '', Shell::csrfToken(), '', []);
        $form = (new Operations($this->app, Access::current(Access::MANAGER)))->orderReceiptForm($order, substr($ui->locale(), 0, 2));

        return $form === null ? null : ['view' => $this->app->make('view')->make('aFina::manager.order-receipt', $form + [
            'ui' => $ui,
            'token' => $ui->csrf,
            // The path only: the manager may be open on another host of the site.
            'url' => parse_url($base, PHP_URL_PATH) . '/scommerce/receipts',
        ])->render()];
    }
}
