<?php

namespace Elcreator\aFina\SCommerce\Payments;

use Illuminate\Container\Container;
use Psr\Log\LoggerInterface;
use Seiger\sCommerce\Interfaces\InstallmentPaymentMethodInterface;
use Seiger\sCommerce\Payment\BasePaymentMethod;

/**
 * One `s_payment_methods` row per aFina payment connection and method code (card, paypal, ...).
 * sCommerce builds it with `new AFinaPaymentMethod($identifier)` for each active row; the admin
 * switches the row on and off, orders it and names it in the sCommerce manager.
 *
 * Implements the installment marker: it charges only `payment_request` amounts, so pay links
 * and pay buttons always pass one.
 */
class AFinaPaymentMethod extends BasePaymentMethod implements InstallmentPaymentMethodInterface
{
    /** Style settings the admin may override; `provider`, `method_code` and `available` are derived. */
    public const STYLE_KEYS = ['icon', 'css_class', 'brand'];

    /** @var array<string, true> reasons already logged in this process, per row */
    private static array $logged = [];

    /** @var array<string, array> availability by currency ('' for none) */
    private array $availability = [];

    public function getName(): string
    {
        return CheckoutPayments::NAME;
    }

    public function getType(): string
    {
        $parsed = CheckoutPayments::parse((string) $this->method->identifier);
        $label = htmlspecialchars((string) __('aFina::global.scommerce_method_type'), ENT_QUOTES);

        return $parsed === null ? "<b>{$label}</b>" : "<b>{$label}</b> ({$this->provider()} · {$parsed[1]})";
    }

    /**
     * Off when the admin switched the row off, its aFina connection cannot take payments now, or the
     * method does not take the storefront's current currency.
     */
    public function isActive(): bool
    {
        return $this->isAvailable(self::payments()?->currentCurrency());
    }

    private function isAvailable(?string $currency): bool
    {
        $availability = $this->availability($currency);

        // Switched off by the admin or not for this currency: expected states, not worth a log line.
        if (!$availability['available'] && !in_array($availability['reason'], ['method_disabled', 'currency_not_supported'], true)) {
            $key = $this->method->identifier . '/' . $availability['reason'];

            if (!isset(self::$logged[$key])) {
                self::$logged[$key] = true;
                self::logger()?->notice('aFina payment method hidden.', ['method' => $this->getIdentifier(), 'reason' => $availability['reason']]);
            }
        }

        return $availability['available'];
    }

    /**
     * Style keys for the theme's list besides the reserved id, key, name, title and description:
     * `provider`, `method_code`, `icon`, `css_class`, `brand` and `available`.
     */
    public function getSettings(): array
    {
        $saved = parent::getSettings();
        $parsed = CheckoutPayments::parse((string) $this->method->identifier);
        $code = $parsed[1] ?? '';
        $manifest = $this->availability()['manifest'];

        $style = [
            'icon' => $code,
            'css_class' => 'afina-payment afina-payment--' . $code,
            'brand' => $manifest?->name ?? $this->provider(),
        ];

        foreach (self::STYLE_KEYS as $key) {
            if (is_string($saved[$key] ?? null) && trim($saved[$key]) !== '') {
                $style[$key] = trim($saved[$key]);
            }
        }

        return $this->settings = ['provider' => $this->provider(), 'method_code' => $code] + $style + ['available' => $this->isActive()];
    }

    /** At checkout `$data` is the order data, whose currency the method must take. */
    public function validatePayment(array $data): bool
    {
        $currency = is_string($data['currency'] ?? null) && trim($data['currency']) !== '' ? strtoupper(trim($data['currency'])) : null;

        return $currency === null ? $this->isActive() : $this->isAvailable($currency);
    }

    public function processPayment(array $data): array|bool
    {
        $payments = self::payments();

        return $payments === null
            ? ['success' => false, 'message' => __('aFina::global.scommerce_payment_unavailable'), 'error_code' => CheckoutPayments::UNAVAILABLE]
            : $payments->pay((bool) $this->method->active, (string) $this->method->identifier, $data);
    }

    /** A form posting the order identifier to the sCommerce pay link; the amount shown is the server-side request. */
    public function payButton(int|string|array $data): string
    {
        try {
            $button = self::payments()?->button((bool) $this->method->active, (string) $this->method->identifier, $data);
        } catch (\Throwable) {
            $button = null; // no button rather than a broken page
        }

        if ($button === null) {
            return '';
        }

        $e = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES);
        $settings = $this->getSettings();
        $action = self::optional(fn () => route('sCommerce.payOrder', ['method' => $this->getIdentifier()]));
        $token = self::optional(static fn () => csrf_token());
        $token = $token === '' ? '' : '<input type="hidden" name="_token" value="' . $e($token) . '">';
        $label = (string) __('aFina::global.scommerce_pay', ['amount' => $button['amount'], 'currency' => $button['currency']]);

        return '<form method="post" action="' . $e($action) . '" class="' . $e($settings['css_class']) . '" data-afina-pay="' . $e($this->getIdentifier()) . '">'
            . $token
            . '<input type="hidden" name="order" value="' . $e($button['identifier']) . '">'
            . '<button type="submit" data-icon="' . $e($settings['icon']) . '">' . $e($label) . '</button>'
            . '</form>';
    }

    /** Credentials live encrypted in the aFina connection, never in this row. */
    public function defineCredentials(): array
    {
        return [];
    }

    public function defineSettings(): array
    {
        $saved = parent::getSettings();
        $fields = [];

        foreach (self::STYLE_KEYS as $key) {
            $fields[$key] = ['type' => 'text', 'label' => __('aFina::global.scommerce_setting_' . $key), 'name' => $key, 'value' => (string) ($saved[$key] ?? '')];
        }

        return ['style' => ['label' => __('aFina::global.scommerce_style'), 'fields' => $fields]];
    }

    /** Test or live comes from the order's checkout context, never from a mode of this row. */
    public function defineAvailableModes(): array
    {
        return [];
    }

    /** @return array{available: bool, reason: string, connection: mixed, manifest: mixed, method: string} */
    private function availability(?string $currency = null): array
    {
        if (isset($this->availability[$currency ?? ''])) {
            return $this->availability[$currency ?? ''];
        }

        $none = ['available' => false, 'reason' => 'finance_unavailable', 'connection' => null, 'manifest' => null, 'method' => ''];

        try {
            return $this->availability[$currency ?? ''] = self::payments()?->availability((bool) $this->method->active, (string) $this->method->identifier, $currency) ?? $none;
        } catch (\Throwable) {
            // A checkout page must render even when the aFina tables cannot be read.
            return $this->availability[$currency ?? ''] = ['reason' => 'error'] + $none;
        }
    }

    private function provider(): string
    {
        return (string) ($this->availability()['connection']?->provider() ?? '');
    }

    /** A helper result, or '' where the site has no router or session (console, tests). */
    private static function optional(\Closure $value): string
    {
        try {
            return (string) $value();
        } catch (\Throwable) {
            return '';
        }
    }

    private static function payments(): ?CheckoutPayments
    {
        $app = Container::getInstance();

        return $app->bound(CheckoutPayments::class) ? $app->make(CheckoutPayments::class) : null;
    }

    private static function logger(): ?LoggerInterface
    {
        $app = Container::getInstance();

        try {
            return $app->bound(LoggerInterface::class) ? $app->make(LoggerInterface::class) : null;
        } catch (\Throwable) {
            return null;
        }
    }
}
