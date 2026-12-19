<?php

namespace Elcreator\aFina\SCommerce;

use Elcreator\aFina\Commerce\ElectronicReason;
use Elcreator\aFina\Commerce\ElectronicReasons;
use Elcreator\aFina\Commerce\OrderLine;
use Elcreator\aFina\Commerce\ShippingMethod;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The delivery "Electronically" of orders with nothing to ship, for which sCommerce stores an empty method.
 *
 * A line is electronic when it is not shipped and a package declared it (ElectronicReasons), or its product is
 * Virtual, or a Service with `scommerce.electronic_services` on. An order gets the method when no line is shipped
 * and at least one is electronic. Nothing here changes prices, taxes or the shipping flags of lines.
 */
final class ElectronicDelivery
{
    /** Key of an order line in `s_orders.products` that holds its reason (ElectronicReason). */
    public const LINE_KEY = 'electronic_reason';

    /** sProduct::MODE_VIRTUAL and MODE_SERVICE. */
    private const MODE_VIRTUAL = 6;
    private const MODE_SERVICE = 7;

    /** @var array<int, int|null> modes read ahead for a page of orders */
    private array $preloaded = [];

    private ?bool $hasModes = null;

    public function __construct(
        private ElectronicReasons $reasons,
        private bool $enabled = true,
        private bool $services = false,
    ) {
    }

    /** @param array<string, mixed> $settings the aFina settings (`cms.settings.aFina`) */
    public static function fromSettings(array $settings, ElectronicReasons $reasons): self
    {
        $settings = is_array($settings['scommerce'] ?? null) ? $settings['scommerce'] : [];

        return new self($reasons, !in_array($settings['electronic_delivery'] ?? 'auto', ['off', false], true), (bool) ($settings['electronic_services'] ?? false));
    }

    /**
     * Marks an order that is about to be saved: the reason on each electronic line and, when nothing is shipped and
     * no method is chosen, the delivery method in the order's language. Does not save. aFina calls it for every
     * checkout; a package that creates orders itself calls it before its first save.
     */
    public function applyTo(Model $order): void
    {
        if (!$this->enabled) {
            return;
        }

        $products = OrderMapper::json($order->getAttribute('products'));
        $lines = $this->resolve(OrderMapper::lines($products, strtoupper((string) $order->getAttribute('currency'))));
        $marked = $products;

        foreach ($lines as $index => $line) {
            if ($line->electronicReason !== null) {
                $marked[$index][self::LINE_KEY] = $line->electronicReason;
            }
        }

        $delivery = OrderMapper::json($order->getAttribute('delivery_info'));
        $method = $delivery['method'] ?? null;
        $free = ($method === null || (is_string($method) && trim($method) === '')) && !(bool) ($delivery['required'] ?? false);
        $title = $free && self::isElectronic($lines) ? $this->title($order->getAttribute('lang')) : null;

        if ($marked !== $products) {
            $order->setAttribute('products', $marked);
        }

        if ($title !== null) {
            $order->setAttribute('delivery_info', ['method' => ShippingMethod::ELECTRONIC, 'title' => $title, 'required' => false] + $delivery + ['cost' => 0]);
        }
    }

    /**
     * The lines with the reasons this site can tell. A reason stored on the line stays; the others are derived.
     *
     * @template TKey of array-key
     * @param array<TKey, OrderLine> $lines
     * @return array<TKey, OrderLine>
     */
    public function resolve(array $lines): array
    {
        if (!$this->enabled) {
            return $lines;
        }

        $open = [];

        foreach ($lines as $index => $line) {
            if ($line->requiresShipping || $line->electronicReason !== null) {
                continue;
            }

            if (($reason = $this->reasons->of($line)) !== null) {
                $lines[$index] = $line->withDerivedReason($reason);
            } elseif ($line->productId > 0) {
                $open[$index] = $line->productId;
            }
        }

        $modes = $open === [] ? [] : $this->modes(array_values(array_unique($open)));

        foreach ($open as $index => $id) {
            $mode = $modes[$id] ?? null;

            if ($mode === self::MODE_VIRTUAL || ($this->services && $mode === self::MODE_SERVICE)) {
                $lines[$index] = $lines[$index]->withDerivedReason(ElectronicReason::DIGITAL);
            }
        }

        return $lines;
    }

    /**
     * The method of an order that stores none; null when a line is shipped, none is electronic or the shop switched
     * electronic delivery off.
     *
     * @param array<array-key, OrderLine> $lines
     */
    public function derivedMethod(array $lines, ?string $lang = null): ?ShippingMethod
    {
        return $this->enabled && self::isElectronic($lines) ? new ShippingMethod(ShippingMethod::ELECTRONIC, $this->title($lang), null, true) : null;
    }

    /**
     * Nothing is shipped and at least one line is electronic.
     *
     * @param array<array-key, OrderLine> $lines
     */
    private static function isElectronic(array $lines): bool
    {
        $electronic = false;

        foreach ($lines as $line) {
            if ($line->requiresShipping) {
                return false;
            }

            $electronic = $electronic || $line->electronicReason !== null;
        }

        return $electronic;
    }

    /**
     * Text for a cart or checkout template, such as "Electronically: gift card code by e-mail"; empty when no line
     * is electronic. In a mixed cart it speaks of the electronic lines only.
     *
     * @param array<mixed> $items the `items` of sCommerce's cart
     */
    public function cartLabel(array $items, string $currency, ?string $lang = null): string
    {
        try {
            return $this->label($this->resolve(OrderMapper::lines($items, strtoupper($currency))), null, $lang);
        } catch (\Throwable) {
            return ''; // A cart must open without it.
        }
    }

    /** The same text for a stored order, in the order's language: order pages and e-mails. */
    public function orderLabel(Model $order): string
    {
        try {
            $delivery = OrderMapper::json($order->getAttribute('delivery_info'));
            $title = ($delivery['method'] ?? null) === ShippingMethod::ELECTRONIC && is_string($delivery['title'] ?? null) ? trim($delivery['title']) : '';
            $lines = OrderMapper::lines(OrderMapper::json($order->getAttribute('products')), strtoupper((string) $order->getAttribute('currency')));

            $lines = $this->resolve($lines);
            $lang = $order->getAttribute('lang');

            // Marked as a whole, such as by a package that gave no reason.
            if ($title !== '' && array_filter($lines, static fn (OrderLine $line) => $line->requiresShipping || $line->electronicReason !== null) === []) {
                return $title;
            }

            return $this->label($lines, $title === '' ? null : $title, $lang);
        } catch (\Throwable) {
            return '';
        }
    }

    /** The name of the method, from `aFina::global.delivery_electronic`. */
    public function title(?string $lang = null): string
    {
        return self::translate('delivery_electronic', $lang) ?? 'Electronically';
    }

    /**
     * Reads the product modes of many orders in one query; an empty list forgets them.
     *
     * @param list<int> $productIds
     */
    public function preload(array $productIds): void
    {
        $this->preloaded = [];

        if ($this->enabled && $productIds !== []) {
            $this->preloaded = $this->modes($productIds) + array_fill_keys($productIds, null);
        }
    }

    /** @param array<array-key, OrderLine> $lines */
    private function label(array $lines, ?string $title, ?string $lang): string
    {
        $reasons = [];

        foreach ($lines as $line) {
            if ($line->electronicReason !== null) {
                $reasons[$line->electronicReason] = self::translate('delivery_reason_' . $line->electronicReason, $lang);
            }
        }

        if ($reasons === []) {
            return '';
        }

        $texts = implode(', ', array_filter($reasons));

        return ($title ?? $this->title($lang)) . ($texts === '' ? '' : ': ' . $texts);
    }

    /**
     * @param list<int> $ids
     * @return array<int, int|null>
     */
    private function modes(array $ids): array
    {
        $missing = array_values(array_filter($ids, fn (int $id) => !array_key_exists($id, $this->preloaded)));
        $modes = array_intersect_key($this->preloaded, array_flip($ids));

        // Asked first: a failed query would abort a surrounding PostgreSQL transaction.
        if ($missing === [] || !($this->hasModes ??= Schema::hasColumn('s_products', 'mode'))) {
            return $modes;
        }

        foreach (array_chunk($missing, 500) as $chunk) {
            foreach (DB::table('s_products')->whereIn('id', $chunk)->pluck('mode', 'id') as $id => $mode) {
                $modes[(int) $id] = (int) $mode;
            }
        }

        return $modes;
    }

    /** sCommerce's language code `base` means the site's own language. Null when there is no such text. */
    private static function translate(string $key, ?string $lang): ?string
    {
        try {
            $text = __('aFina::global.' . $key, [], $lang === null || $lang === '' || $lang === 'base' ? null : $lang);
        } catch (\Throwable) {
            return null;
        }

        return is_string($text) && $text !== '' && !str_contains($text, '::') ? $text : null;
    }
}
