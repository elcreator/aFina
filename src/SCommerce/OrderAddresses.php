<?php

namespace Elcreator\aFina\SCommerce;

use Carbon\Carbon;
use Elcreator\aFina\Addresses\OrderAddressWriter;
use Elcreator\aFina\Commerce\NotFoundException;
use Illuminate\Database\Eloquent\Model;

/** Writes the payer's address into `user_info.address` of an sCommerce order, with a manager note about it. */
final class OrderAddresses implements OrderAddressWriter
{
    public function __construct(private SCommerceAdapter $adapter)
    {
    }

    public function source(): string
    {
        return OrderMapper::SOURCE;
    }

    public function write(string $localId, array $fields, string $actor): void
    {
        // The model's own connection: another one would not hold its row lock.
        $this->adapter->orders()->getConnection()->transaction(function () use ($localId, $fields, $actor): void {
            $order = $this->adapter->orders()->whereKey($localId)->lockForUpdate()->first();

            if (!$order instanceof Model || $order->getAttribute('deleted_at') !== null) {
                throw new NotFoundException("sCommerce order {$localId} does not exist.");
            }

            $user = OrderMapper::json($order->getAttribute('user_info'));
            $user['address'] = is_array($user['address'] ?? null) ? $user['address'] : [];

            foreach ($fields as $field => $value) {
                $user['address'][CheckoutAddress::KEYS[$field]] = $value;
            }

            $order->setAttribute('user_info', $user);

            if (array_key_exists('manager_notes', $order->getAttributes())) {
                $notes = OrderMapper::json($order->getAttribute('manager_notes'));
                $notes[] = [
                    // No values: the note outlives an erasure of the buyer's data.
                    'comment' => 'aFina: ' . implode(', ', array_keys($fields)) . " of the billing address completed by {$actor}.",
                    'timestamp' => Carbon::now()->toDateTimeString(),
                    'user_id' => preg_match('/^manager:(\d+)$/D', $actor, $m) === 1 ? (int) $m[1] : 0,
                ];
                $order->setAttribute('manager_notes', $order->hasCast('manager_notes') ? $notes : json_encode($notes, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
            }

            $order->save();
        }, 3);
    }
}
